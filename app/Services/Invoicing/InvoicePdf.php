<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\GstRegistration;
use App\Enums\GstSupply;
use App\Models\Company;
use App\Models\CompanyLut;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceSettings;
use App\Models\Quote;
use App\Services\Reports\Exports\Pdf;
use App\Services\Tax\GstStates;
use App\Support\Fx;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The invoice, quote and credit note PDFs (D166, Rule 46 of the CGST Rules): the supplier's
 * name, address and GSTIN; a serial number of up to 16 characters, unique in the year; the
 * date; the recipient's name, address, GSTIN and state; per line the description, HSN/SAC,
 * quantity, unit, value, taxable value, rate and CGST/SGST/IGST; the place of supply with
 * its state and code; whether tax is payable on reverse charge (never, for these
 * services); and the signatory. A composition company issues a bill of supply with the
 * composition declaration; an unregistered one a plain invoice. [VERIFY] layout with the CA.
 */
final class InvoicePdf
{
    public function __construct(private readonly Pdf $pdf) {}

    public function render(Company $company, Invoice|Quote|CreditNote $document): string
    {
        return $this->pdf->render('documents.invoice', $this->data($company, $document));
    }

    public static function filename(Invoice|Quote|CreditNote $document): string
    {
        $number = $document instanceof Invoice ? ($document->number ?? 'draft-'.$document->id) : $document->number;

        return str_replace('/', '-', $number).'.pdf';
    }

    /** @return array<string, mixed> */
    public function data(Company $company, Invoice|Quote|CreditNote $document): array
    {
        $invoice = $document instanceof CreditNote ? $document->invoice : null;
        $source = $invoice ?? $document;
        /** @var Invoice|Quote $source */
        $client = $source->client;
        $settings = InvoiceSettings::for($company);
        $supply = $source->supplyKind();
        $lines = $document->lines;
        $balance = $document instanceof Invoice ? $document->balance() : 0;
        // A foreign-currency document prints its prices in that currency, values and tax in rupees (D173).
        $currency = $source->currency;
        $foreign = ! $currency->isHome();
        $rate = $source->exchange_rate_micro;
        $inCurrency = fn (int $minor): string => $foreign ? e(Fx::format($minor, $currency)) : Pdf::money($minor);
        $exportOption = $invoice->export_option ?? ($document instanceof Invoice ? $document->export_option : null);
        $lutId = $invoice->lut_id ?? ($document instanceof Invoice ? $document->lut_id : null);
        $lut = $lutId === null ? null : CompanyLut::query()->withoutGlobalScope('company')->find($lutId);
        $billed = $document instanceof Invoice ? ($foreign ? (int) $document->foreign_total_minor : $document->billedPaise()) : 0;
        $owed = $document instanceof Invoice ? ($document->foreignBalance() ?? $balance) : 0;

        $title = match (true) {
            $document instanceof Quote => 'Quotation',
            $document instanceof CreditNote => 'Credit note',
            $company->gst_registration === GstRegistration::Composition => 'Bill of supply',
            $company->gst_registration === GstRegistration::Regular => 'Tax invoice',
            default => 'Invoice',
        };

        $vpa = $settings->upi_vpa;
        $qr = $document instanceof Invoice && ! $document->isDraft() && ! $foreign && $balance > 0 && $vpa !== null
            ? self::upiQr($vpa, $company->legal_name ?? $company->name, $balance, (string) $document->number)
            : null;

        return [
            'title' => $title,
            'docTitle' => $title.' '.($document instanceof Invoice ? ($document->number ?? 'draft') : $document->number),
            'company' => $company->name,
            'logo' => Pdf::logo($company),
            'supplier' => [
                'name' => $company->legal_name ?? $company->name,
                'address' => $company->address,
                'gstin' => $company->gstin,
                'state' => $company->state_code === null ? null : GstStates::name($company->state_code).' ('.$company->state_code.')',
            ],
            'recipient' => [
                'name' => $client->billingName(),
                'address' => $client->billing_address,
                'gstin' => $client->gstin,
                'state' => $client->state_code === null ? ($client->country ?? null) : GstStates::name($client->state_code).' ('.$client->state_code.')',
            ],
            'number' => $document instanceof Invoice ? ($document->number ?? 'Draft — not yet issued') : $document->number,
            'draft' => $document instanceof Invoice && $document->isDraft(),
            'date' => ($document instanceof CreditNote ? $document->issued_on : $document->issue_date)->format('j M Y'),
            'due' => $document instanceof Invoice ? $document->due_date->format('j M Y') : null,
            'validUntil' => $document instanceof Quote ? $document->valid_until?->format('j M Y') : null,
            'against' => $invoice === null ? null : ['number' => $invoice->number, 'date' => $invoice->issue_date->format('j M Y')],
            'reason' => $document instanceof CreditNote ? $document->reason : null,
            'placeOfSupply' => $supply === GstSupply::Export ? 'Outside India (96)' : (GstStates::name($source->place_of_supply).' ('.$source->place_of_supply.')'),
            'interState' => in_array($supply, [GstSupply::Inter, GstSupply::Export], true),
            'export' => $supply === GstSupply::Export,
            'exportNote' => $supply !== GstSupply::Export ? null : ($exportOption === 'igst'
                ? 'Supply meant for export on payment of integrated tax.'
                : 'Supply meant for export under LUT without payment of integrated tax'.($lut !== null ? ' (LUT ARN '.$lut->arn.', dated '.$lut->filed_on->format('j M Y').').' : '.')),
            'foreign' => $foreign,
            'currency' => $currency->value,
            'rate' => $foreign && $rate !== null ? 'Exchange rate: ₹'.Fx::formatRate($rate).' per '.$currency->value.'. Taxable value and tax in rupees.' : null,
            'igstRefund' => $exportOption === 'igst',
            'charges' => $company->gst_registration->isRegular(),
            'composition' => $company->gst_registration === GstRegistration::Composition,
            'lines' => $lines->map(fn ($l) => [
                'description' => $l->description,
                'hsn' => $l->hsn_sac,
                'quantity' => $l->quantity(),
                'unit' => $l->unit,
                'price' => $inCurrency($foreign ? (int) $l->foreign_unit_minor : $l->unit_paise),
                'taxable' => Pdf::money($l->taxable_paise),
                'rate' => rtrim(rtrim(number_format($l->rate_bps / 100, 2), '0'), '.').'%',
                'cgst' => Pdf::money($l->cgst_paise),
                'sgst' => Pdf::money($l->sgst_paise),
                'igst' => Pdf::money($l->igst_paise),
                'total' => $foreign ? $inCurrency((int) $l->foreign_taxable_minor) : Pdf::money($l->taxable_paise + $l->gstPaise()),
            ])->all(),
            'totals' => [
                'taxable' => Pdf::money($document->subtotal_paise),
                'cgst' => Pdf::money($document->cgst_paise),
                'sgst' => Pdf::money($document->sgst_paise),
                'igst' => Pdf::money($document->igst_paise),
                'total' => Pdf::money($document->total_paise),
                'billed' => $exportOption === 'igst' ? Pdf::money($document->total_paise - $document->igst_paise) : null,
                'foreign' => $foreign ? $inCurrency((int) $document->foreign_total_minor) : null,
                'words' => self::words($exportOption === 'igst' ? $document->total_paise - $document->igst_paise : $document->total_paise),
            ],
            'paid' => $document instanceof Invoice && ! $document->isDraft() && $owed < $billed ? $inCurrency($billed - $owed) : null,
            'balance' => $document instanceof Invoice && ! $document->isDraft() && $owed > 0 && $owed < $billed ? $inCurrency($owed) : null,
            'notes' => $source->notes,
            'terms' => $source->terms,
            'footer' => $settings->footer,
            'bank' => $document instanceof CreditNote ? null : $settings->bank_details,
            'upi' => $qr === null ? null : ['vpa' => $vpa, 'qr' => $qr],
            'link' => $document instanceof Invoice && $balance > 0 ? $document->payment_link_url : null,
            'signatory' => $settings->signatory,
        ];
    }

    /** A UPI QR code for what's owed, as an SVG data URI. */
    public static function upiQr(string $vpa, string $payee, int $paise, string $note): string
    {
        $uri = 'upi://pay?'.http_build_query([
            'pa' => $vpa, 'pn' => mb_substr($payee, 0, 50), 'am' => number_format($paise / 100, 2, '.', ''), 'cu' => 'INR', 'tn' => 'Invoice '.$note,
        ], '', '&', PHP_QUERY_RFC3986);

        $svg = (new Writer(new ImageRenderer(new RendererStyle(160, 1), new SvgImageBackEnd)))->writeString($uri);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** "Rupees One Lakh Eighteen Thousand and Fifty Paise Only", in the Indian system. */
    public static function words(int $paise): string
    {
        $rupees = intdiv(abs($paise), 100);
        $p = abs($paise) % 100;
        $text = 'Rupees '.($rupees === 0 ? 'Zero' : self::indian($rupees));

        return $text.($p > 0 ? ' and '.self::below100($p).' Paise' : '').' Only';
    }

    private static function indian(int $n): string
    {
        $parts = [];

        foreach ([[10_000_000, 'Crore'], [100_000, 'Lakh'], [1000, 'Thousand'], [100, 'Hundred']] as [$size, $name]) {
            if ($n >= $size) {
                $count = intdiv($n, $size);
                $parts[] = ($size === 10_000_000 ? self::indian($count) : self::below100($count)).' '.$name;
                $n %= $size;
            }
        }

        if ($n > 0) {
            $parts[] = self::below100($n);
        }

        return implode(' ', $parts);
    }

    private static function below100(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

        return $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)].' '.$ones[$n % 10]);
    }
}
