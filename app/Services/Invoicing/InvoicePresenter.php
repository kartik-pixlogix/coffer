<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\AttributionMode;
use App\Enums\CategoryKind;
use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Enums\ProjectStatus;
use App\Models\BillingLine;
use App\Models\Category;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyLut;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceSettings;
use App\Models\InvoiceWriteOff;
use App\Models\MoneyAccount;
use App\Models\Partner;
use App\Models\Project;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Services\Fx\ExchangeRates;
use App\Services\Tax\GstStates;
use App\Services\Tax\TaxOptions;
use App\Support\Fx;
use Carbon\CarbonImmutable;

/**
 * The Inertia props for the invoicing pages (D166–D170), so controllers stay thin and every
 * page gets the same shape (resources/js/types/invoicing.ts).
 */
final class InvoicePresenter
{
    /** @return array<string, mixed> */
    public static function clientRow(Client $c, int $outstanding = 0): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'legalName' => $c->legal_name,
            'kind' => $c->kind->value,
            'kindLabel' => $c->kind->label(),
            'gstin' => $c->gstin,
            'stateCode' => $c->state_code,
            'stateName' => GstStates::name($c->state_code),
            'country' => $c->country,
            'billingAddress' => $c->billing_address,
            'contactName' => $c->contact_name,
            'email' => $c->email,
            'ccEmails' => $c->cc_emails,
            'phone' => $c->phone,
            'paymentTermsDays' => $c->payment_terms_days,
            'notes' => $c->notes,
            'currency' => $c->currency->value,
            'archived' => $c->archived_at !== null,
            'outstandingPaise' => $outstanding,
        ];
    }

    /** @return array<string, mixed> */
    public static function invoiceRow(Invoice $i, CarbonImmutable $today): array
    {
        $state = $i->state($today);

        return [
            'id' => $i->id,
            'number' => $i->number,
            'client' => $i->client->name,
            'clientId' => $i->client_id,
            'issueDate' => $i->issue_date->toDateString(),
            'dueDate' => $i->due_date->toDateString(),
            'totalPaise' => $i->total_paise,
            'balancePaise' => $i->balance(),
            'currency' => $i->currency->value,
            'foreignTotalMinor' => $i->foreign_total_minor,
            'foreignBalanceMinor' => $i->foreignBalance(),
            'status' => $state->value,
            'statusLabel' => $state->label(),
            'tone' => $state->tone(),
            'daysOverdue' => $i->isDraft() ? 0 : $i->daysOverdue($today),
            'sent' => $i->sent_at !== null,
            'recurring' => $i->recurring_invoice_id !== null,
        ];
    }

    /** @return array<string, mixed> */
    public static function quoteRow(Quote $q, CarbonImmutable $today): array
    {
        return [
            'id' => $q->id,
            'number' => $q->number,
            'client' => $q->client->name,
            'clientId' => $q->client_id,
            'issueDate' => $q->issue_date->toDateString(),
            'validUntil' => $q->valid_until?->toDateString(),
            'totalPaise' => $q->total_paise,
            'currency' => $q->currency->value,
            'foreignTotalMinor' => $q->foreign_total_minor,
            'status' => $q->status->value,
            'statusLabel' => $q->isExpired($today) ? 'Expired' : $q->status->label(),
            'tone' => $q->isExpired($today) ? 'warn' : $q->status->tone(),
            'invoiceId' => $q->invoice_id,
        ];
    }

    /** @return array<string, mixed> */
    public static function recurringRow(RecurringInvoice $r): array
    {
        return [
            'id' => $r->id,
            'name' => $r->name,
            'client' => $r->client->name,
            'clientId' => $r->client_id,
            'frequency' => $r->frequency->value,
            'frequencyLabel' => $r->frequency->label(),
            'nextIssueOn' => $r->next_issue_on->toDateString(),
            'endsOn' => $r->ends_on?->toDateString(),
            'lastIssuedOn' => $r->last_issued_on?->toDateString(),
            'totalPaise' => $r->total_paise,
            'autoSend' => $r->auto_send,
            'active' => $r->active,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function lines(Invoice|Quote|RecurringInvoice|CreditNote $document): array
    {
        return array_values($document->lines->map(fn (BillingLine $l) => [
            'id' => $l->id,
            'description' => $l->description,
            'hsnSac' => $l->hsn_sac,
            'unit' => $l->unit,
            'quantity' => $l->quantity(),
            'unitPaise' => $l->unit_paise,
            'foreignUnitMinor' => $l->foreign_unit_minor,
            'foreignTaxableMinor' => $l->foreign_taxable_minor,
            'rateBps' => $l->rate_bps,
            'taxablePaise' => $l->taxable_paise,
            'cgstPaise' => $l->cgst_paise,
            'sgstPaise' => $l->sgst_paise,
            'igstPaise' => $l->igst_paise,
        ])->all());
    }

    /** @return array<string, mixed> the shared editable fields of a document, for the editor */
    public static function document(Invoice|Quote|RecurringInvoice $d): array
    {
        return [
            'id' => $d->id,
            'clientId' => $d->client_id,
            'categoryId' => $d->category_id,
            'projectId' => $d->project_id,
            'broughtInBy' => $d->brought_in_by,
            'notes' => $d->notes,
            'terms' => $d->terms,
            'lines' => self::lines($d),
            'currency' => $d instanceof RecurringInvoice ? 'INR' : $d->currency->value,
            'exchangeRate' => $d instanceof RecurringInvoice || $d->exchange_rate_micro === null ? null : Fx::formatRate($d->exchange_rate_micro),
            'exportOption' => $d instanceof Invoice ? $d->export_option : null,
            ...match (true) {
                $d instanceof Invoice => ['number' => $d->number, 'issueDate' => $d->issue_date->toDateString(), 'dueDate' => $d->due_date->toDateString()],
                $d instanceof Quote => ['number' => $d->number, 'issueDate' => $d->issue_date->toDateString(), 'validUntil' => $d->valid_until?->toDateString()],
                default => [
                    'name' => $d->name, 'frequency' => $d->frequency->value, 'nextIssueOn' => $d->next_issue_on->toDateString(),
                    'endsOn' => $d->ends_on?->toDateString(), 'paymentTermsDays' => $d->payment_terms_days, 'autoSend' => $d->auto_send, 'active' => $d->active,
                ],
            },
        ];
    }

    /** @return array<string, mixed> what the editor's pickers offer */
    public static function editorOptions(Company $company): array
    {
        $settings = InvoiceSettings::for($company);

        return [
            'clients' => Client::query()->whereNull('archived_at')->orderBy('name')->get()->map(fn (Client $c) => [
                'id' => $c->id, 'name' => $c->name, 'kind' => $c->kind->value, 'gstin' => $c->gstin,
                'placeOfSupply' => BillingMath::placeOfSupply($company, $c), 'supply' => BillingMath::supply($company, $c)->value,
                'paymentTermsDays' => $c->payment_terms_days ?? $settings->payment_terms_days, 'email' => $c->email, 'currency' => $c->currency->value,
            ])->values(),
            'categories' => Category::query()->where('kind', CategoryKind::Income->value)->whereNull('archived_at')->orderBy('position')->orderBy('name')->get()
                ->map(fn (Category $c) => ['value' => (string) $c->id, 'label' => $c->name])->values(),
            'partners' => Partner::query()->whereNull('archived_at')->orderBy('position')->orderBy('id')->get()
                ->map(fn (Partner $p) => ['value' => (string) $p->id, 'label' => $p->name])->values(),
            'projects' => Project::query()->where('status', ProjectStatus::Active->value)->orderBy('name')->get()
                ->map(fn (Project $p) => ['value' => (string) $p->id, 'label' => $p->name])->values(),
            'tax' => TaxOptions::for($company),
            'pooled' => $company->attribution_mode === AttributionMode::JvPooled,
            'paymentTermsDays' => $settings->payment_terms_days,
            'today' => CarbonImmutable::today()->toDateString(),
            'rates' => array_map(fn (?int $r) => $r === null ? null : Fx::formatRate($r), app(ExchangeRates::class)->suggestions($company, CarbonImmutable::today())),
            'currencies' => Currency::options(),
            'luts' => CompanyLut::query()->orderBy('valid_from')->get()
                ->map(fn (CompanyLut $l) => ['arn' => $l->arn, 'validFrom' => $l->valid_from->toDateString(), 'validTo' => $l->valid_to->toDateString()])->values(),
        ];
    }

    /** @return array<string, mixed> everything the invoice page shows */
    public static function invoiceDetail(Company $company, Invoice $i, CarbonImmutable $today): array
    {
        $state = $i->state($today);
        $credited = app(Invoices::class)->creditedByLine($i);
        $creditedForeign = $i->isForeign() ? app(Invoices::class)->creditedByLine($i, true) : [];
        $lut = $i->lut_id === null ? null : CompanyLut::query()->find($i->lut_id);

        return [
            ...self::invoiceRow($i, $today),
            'supply' => $i->supply,
            'exchangeRate' => $i->exchange_rate_micro === null ? null : Fx::formatRate($i->exchange_rate_micro),
            'exportOption' => $i->export_option,
            'lutArn' => $lut?->arn,
            'payablePaise' => $i->payable_paise,
            'settledPaise' => $i->settled_paise,
            'placeOfSupply' => $i->place_of_supply === null ? 'Outside India' : GstStates::name($i->place_of_supply).' ('.$i->place_of_supply.')',
            'category' => $i->category->name,
            'project' => $i->project?->name,
            'broughtInBy' => $i->broughtInBy?->name,
            'notes' => $i->notes,
            'terms' => $i->terms,
            'subtotalPaise' => $i->subtotal_paise,
            'cgstPaise' => $i->cgst_paise,
            'sgstPaise' => $i->sgst_paise,
            'igstPaise' => $i->igst_paise,
            'receivedPaise' => $i->received_paise,
            'tdsPaise' => $i->tds_paise,
            'creditedPaise' => $i->credited_paise,
            'writtenOffPaise' => $i->written_off_paise,
            'lines' => array_map(fn (array $l) => [
                ...$l,
                'creditablePaise' => $l['taxablePaise'] - ($credited[$l['id']] ?? 0),
                'creditableMinor' => $l['foreignTaxableMinor'] === null ? null : $l['foreignTaxableMinor'] - ($creditedForeign[$l['id']] ?? 0),
            ], self::lines($i)),
            'clientDetail' => self::clientRow($i->client),
            'paymentLinkUrl' => $state === InvoiceStatus::Paid ? null : $i->payment_link_url,
            'sentAt' => $i->sent_at?->toIso8601String(),
            'remindersSent' => $i->reminders_sent,
            'quoteId' => $i->quote_id,
            'payments' => $i->payments->map(fn (InvoicePayment $p) => [
                'id' => $p->id, 'receivedOn' => $p->received_on->toDateString(), 'amountPaise' => $p->amount_paise, 'tdsPaise' => $p->tds_paise,
                'tdsSection' => $p->tds_section?->label(), 'method' => $p->method->label(), 'reference' => $p->reference,
                'account' => $p->moneyAccount->name, 'voucher' => $p->voucher(), 'gateway' => $p->gateway_payment_id !== null,
                'foreignMinor' => $p->foreign_minor, 'rate' => $p->exchange_rate_micro === null ? null : Fx::formatRate($p->exchange_rate_micro), 'fxPaise' => $p->fx_paise,
            ])->values(),
            'creditNotes' => $i->creditNotes->map(fn (CreditNote $n) => [
                'id' => $n->id, 'number' => $n->number, 'issuedOn' => $n->issued_on->toDateString(), 'reason' => $n->reason, 'totalPaise' => $n->total_paise,
                'foreignTotalMinor' => $n->foreign_total_minor,
            ])->values(),
            'writeOffs' => $i->writeOffs->map(fn (InvoiceWriteOff $w) => [
                'id' => $w->id, 'writtenOffOn' => $w->written_off_on->toDateString(), 'amountPaise' => $w->amount_paise, 'foreignMinor' => $w->foreign_minor, 'reason' => $w->reason, 'voucher' => $w->voucher(),
            ])->values(),
            // Rupee accounts, and accounts in the invoice's own currency (D172).
            'accounts' => MoneyAccount::query()->whereNull('archived_at')->whereIn('currency', array_unique([Currency::INR->value, $i->currency->value]))
                ->orderBy('position')->orderBy('id')->get()
                ->map(fn (MoneyAccount $a) => ['value' => (string) $a->id, 'label' => $a->currency->isHome() ? $a->name : $a->name.' ('.$a->currency->value.')', 'currency' => $a->currency->value])->values(),
            'razorpayReady' => InvoiceSettings::for($company)->razorpayReady(),
        ];
    }
}
