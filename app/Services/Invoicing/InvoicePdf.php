<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\GstRegistration;
use App\Enums\GstSupply;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoiceSettings;
use App\Models\Quote;
use App\Services\Reports\Exports\Pdf;
use App\Services\Tax\GstStates;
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

        $title = match (true) {
            $document instanceof Quote => 'Quotation',
            $document instanceof CreditNote => 'Credit note',
            $company->gst_registration === GstRegistration::Composition => 'Bill of supply',
            $company->gst_registration === GstRegistration::Regular => 'Tax invoice',
            default => 'Invoice',
        };

        $vpa = $settings->upi_vpa;
        $qr = $document instanceof Invoice && ! $document->isDraft() && $balance > 0 && $vpa !== null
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
            'charges' => $company->gst_registration->isRegular(),
            'composition' => $company->gst_registration === GstRegistration::Composition,
            'lines' => $lines->map(fn ($l) => [
                'description' => $l->description,
                'hsn' => $l->hsn_sac,
                'quantity' => $l->quantity(),
                'unit' => $l->unit,
                'price' => Pdf::money($l->unit_paise),
                'taxable' => Pdf::money($l->taxable_paise),
                'rate' => rtrim(rtrim(number_format($l->rate_bps / 100, 2), '0'), '.').'%',
                'cgst' => Pdf::money($l->cgst_paise),
                'sgst' => Pdf::money($l->sgst_paise),
                'igst' => Pdf::money($l->igst_paise),
                'total' => Pdf::money($l->taxable_paise + $l->gstPaise()),
            ])->all(),
            'totals' => [
                'taxable' => Pdf::money($document->subtotal_paise),
                'cgst' => Pdf::money($document->cgst_paise),
                'sgst' => Pdf::money($document->sgst_paise),
                'igst' => Pdf::money($document->igst_paise),
                'total' => Pdf::money($document->total_paise),
                'words' => self::words($document->total_paise),
            ],
            'paid' => $document instanceof Invoice && ! $document->isDraft() && $balance < $document->total_paise ? Pdf::money($document->total_paise - $balance) : null,
            'balance' => $document instanceof Invoice && ! $document->isDraft() && $balance > 0 && $balance < $document->total_paise ? Pdf::money($balance) : null,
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
