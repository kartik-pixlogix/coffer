<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\ClientKind;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\TdsSection;
use App\Ledger\Exceptions\LedgerException;
use App\Ledger\Exceptions\PeriodLockedException;
use App\Ledger\LedgerPoster;
use App\Ledger\Postings;
use App\Models\BillingLine;
use App\Models\Category;
use App\Models\Client;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceSettings;
use App\Models\InvoiceWriteOff;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\Partner;
use App\Models\User;
use App\Services\Finance\PeriodGuard;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Invoices from draft to settled (D166, D169). Every money event posts through Postings in a
 * transaction with the invoice row locked, so two receipts can't both take the last rupee.
 * Issued invoices and credit notes are never reversed or deleted: their numbers are GST
 * serials and must stay gapless. Receipts and write-offs can be deleted (their entries are
 * reversed). Dates in a closed year are refused.
 *
 * @phpstan-import-type Line from BillingMath
 */
final class Invoices
{
    public function __construct(
        private readonly Postings $postings,
        private readonly LedgerPoster $poster,
        private readonly PeriodGuard $periods,
        private readonly RazorpayLinks $razorpay,
    ) {}

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<Line>  $lines
     */
    public function saveDraft(Company $company, ?Invoice $invoice, array $fields, array $lines, User $by): Invoice
    {
        if ($invoice !== null && ! $invoice->isDraft()) {
            throw ValidationException::withMessages(['invoice' => 'An issued invoice can’t be changed. Raise a credit note instead.']);
        }

        return DB::transaction(function () use ($company, $invoice, $fields, $lines, $by): Invoice {
            $invoice ??= new Invoice(['company_id' => $company->id, 'status' => InvoiceStatus::Draft->value, 'created_by' => $by->id]);
            $invoice->fill($fields);
            $invoice->save();
            BillingMath::save($invoice, $company->id, $lines);

            return $invoice;
        });
    }

    /** A new draft with the same client and lines, dated today. */
    public function duplicate(Company $company, Invoice $source, User $by): Invoice
    {
        $today = CarbonImmutable::today();
        $terms = $this->terms($company, $source->client);
        $supply = BillingMath::supply($company, $source->client);
        $lines = array_map(fn (array $l) => BillingMath::price($l, $supply), BillingMath::copy($source));

        return $this->saveDraft($company, null, [
            'client_id' => $source->client_id,
            'supply' => $supply->value,
            'place_of_supply' => BillingMath::placeOfSupply($company, $source->client),
            'category_id' => $source->category_id,
            'project_id' => $source->project_id,
            'brought_in_by' => $source->brought_in_by,
            'notes' => $source->notes,
            'terms' => $source->terms,
            'issue_date' => $today->toDateString(),
            'due_date' => $today->addDays($terms)->toDateString(),
            ...BillingMath::totals($lines),
        ], $lines, $by);
    }

    public function deleteDraft(Invoice $invoice): void
    {
        if (! $invoice->isDraft()) {
            throw ValidationException::withMessages(['invoice' => 'An issued invoice can’t be deleted. Raise a credit note to cancel it.']);
        }

        DB::transaction(function () use ($invoice): void {
            BillingLine::query()->where('lineable_type', $invoice->getMorphClass())->where('lineable_id', $invoice->id)->delete();
            $invoice->delete();
        });
    }

    /**
     * Issues a draft: prices it again for the client's place of supply today, takes the next
     * INV number and posts it.
     */
    public function issue(Company $company, Invoice $draft, User $by): Invoice
    {
        $this->periods->assertOpen($company, [$draft->issue_date], 'issue_date');

        return $this->periods->run(fn () => DB::transaction(function () use ($company, $draft, $by): Invoice {
            /** @var Invoice $invoice */
            $invoice = Invoice::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();

            if (! $invoice->isDraft()) {
                throw ValidationException::withMessages(['invoice' => 'This invoice has already been issued.']);
            }

            $client = $invoice->client;

            if ($client->trashed() || $client->archived_at !== null) {
                throw ValidationException::withMessages(['client_id' => 'The client is archived. Pick an active client first.']);
            }

            if ($client->kind === ClientKind::Registered && $client->gstin === null) {
                throw ValidationException::withMessages(['client_id' => 'Add the client’s GSTIN before issuing.']);
            }

            $supply = BillingMath::supply($company, $client);
            $lines = array_map(fn (array $l) => BillingMath::price($l, $supply), BillingMath::copy($invoice));

            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
            }

            $totals = BillingMath::totals($lines);

            if ($totals['total_paise'] <= 0) {
                throw ValidationException::withMessages(['lines' => 'An invoice needs a total above ₹0.']);
            }

            BillingMath::save($invoice, $company->id, $lines);
            $invoice->fill([...$totals, 'supply' => $supply->value, 'place_of_supply' => BillingMath::placeOfSupply($company, $client)]);

            $category = Category::query()->findOrFail($invoice->category_id);
            $broughtBy = $invoice->brought_in_by === null ? null : Partner::query()->find($invoice->brought_in_by);

            try {
                $entry = $this->postings->invoice($company, $invoice->issue_date, $client, $category, $totals['subtotal_paise'], [
                    'cgst' => $totals['cgst_paise'], 'sgst' => $totals['sgst_paise'], 'igst' => $totals['igst_paise'],
                ], $broughtBy, $invoice->project_id, 'Invoice to '.$client->name, $invoice, $by);
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['invoice' => $e->getMessage()]);
            }

            $invoice->fill([
                'status' => InvoiceStatus::Issued->value,
                'number' => $entry->voucher_no,
                'journal_entry_id' => $entry->id,
                'issued_by' => $by->id,
            ]);
            $invoice->save();

            return $invoice;
        }), 'issue_date');
    }

    /**
     * Money received against an invoice. A Razorpay payment may come in after the invoice was
     * settled by hand; then `$allowOverpay` records it all and the client is in credit.
     */
    public function receive(Company $company, Invoice $invoice, CarbonImmutable $on, int $amount, int $tds, ?TdsSection $section, MoneyAccount $into, PaymentMethod $method, ?string $reference, ?User $by, ?string $gatewayId = null, bool $allowOverpay = false): InvoicePayment
    {
        $this->periods->assertOpen($company, [$on], 'received_on');

        $payment = $this->periods->run(fn () => DB::transaction(function () use ($company, $invoice, $on, $amount, $tds, $section, $into, $method, $reference, $by, $gatewayId, $allowOverpay): InvoicePayment {
            $locked = $this->lock($invoice);

            if ($locked->isDraft()) {
                throw ValidationException::withMessages(['invoice' => 'Issue the invoice before recording a payment.']);
            }

            if ($amount <= 0 || $tds < 0) {
                throw ValidationException::withMessages(['amount_paise' => 'Enter the amount received.']);
            }

            if ($tds > 0 && $section === null) {
                throw ValidationException::withMessages(['tds_section' => 'Pick the section the client deducted TDS under.']);
            }

            if (! $allowOverpay && $amount + $tds > $locked->balance()) {
                throw ValidationException::withMessages(['amount_paise' => $locked->balance() > 0
                    ? 'That’s more than the '.Money::format($locked->balance()).' still owed.'
                    : 'Nothing is owed on this invoice.']);
            }

            $payment = InvoicePayment::query()->create([
                'company_id' => $company->id,
                'invoice_id' => $locked->id,
                'received_on' => $on->toDateString(),
                'amount_paise' => $amount,
                'tds_paise' => $tds,
                'tds_section' => $tds > 0 ? $section : null,
                'money_account_id' => $into->id,
                'method' => $method,
                'reference' => $reference,
                'gateway_payment_id' => $gatewayId,
                'created_by' => $by?->id,
            ]);

            $entry = $this->postings->receipt($company, $on, $locked->client, $amount, $tds, $into,
                'Receipt for '.$locked->number.($reference ? " ({$reference})" : ''), $payment, $by);
            $payment->update(['journal_entry_id' => $entry->id]);
            $this->refresh($locked);

            return $payment;
        }), 'received_on');

        $this->closeLinkIfSettled($company, $invoice);

        return $payment;
    }

    public function deletePayment(Company $company, InvoicePayment $payment, User $by): void
    {
        $this->periods->assertOpen($company, [$payment->received_on], 'received_on');
        $this->periods->run(fn () => DB::transaction(function () use ($payment, $by): void {
            $invoice = $this->lock($payment->invoice);
            $this->reverse($payment->journal_entry_id, 'Deleted — receipt for '.$invoice->number, $by);
            $payment->delete();
            $this->refresh($invoice);
        }), 'received_on');
    }

    /**
     * A credit note against some or all of an invoice's lines (D169). Each line credits up to
     * what's left of it after earlier credit notes, and the whole note up to what's still owed.
     *
     * @param  array<int, int>  $credits  invoice line id → taxable value to credit
     */
    public function credit(Company $company, Invoice $invoice, CarbonImmutable $on, string $reason, array $credits, User $by): CreditNote
    {
        $this->periods->assertOpen($company, [$on], 'issued_on');

        $note = $this->periods->run(fn () => DB::transaction(function () use ($company, $invoice, $on, $reason, $credits, $by): CreditNote {
            $locked = $this->lock($invoice);

            if ($locked->isDraft()) {
                throw ValidationException::withMessages(['invoice' => 'A draft can simply be deleted.']);
            }

            if ($on->lt($locked->issue_date)) {
                throw ValidationException::withMessages(['issued_on' => 'A credit note can’t be dated before its invoice.']);
            }

            $supply = $locked->supplyKind();
            $already = $this->creditedByLine($locked);
            $lines = [];
            $errors = [];

            foreach ($locked->lines as $i => $line) {
                $amount = $credits[$line->id] ?? 0;

                if ($amount === 0) {
                    continue;
                }

                $left = $line->taxable_paise - ($already[$line->id] ?? 0);

                if ($amount < 0 || $amount > $left) {
                    $errors["lines.{$line->id}"] = 'Credit up to the '.Money::format($left).' left on this line.';

                    continue;
                }

                $lines[] = BillingMath::price([
                    'position' => $i, 'source_line_id' => $line->id, 'description' => $line->description, 'hsn_sac' => $line->hsn_sac,
                    'unit' => $line->unit, 'quantity_milli' => $amount === $line->taxable_paise ? $line->quantity_milli : 1000,
                    'unit_paise' => $amount === $line->taxable_paise ? $line->unit_paise : $amount, 'rate_bps' => $line->rate_bps,
                ], $supply, $amount);
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            if ($lines === []) {
                throw ValidationException::withMessages(['lines' => 'Pick at least one line to credit.']);
            }

            $totals = BillingMath::totals($lines);

            if ($totals['total_paise'] > $locked->balance()) {
                throw ValidationException::withMessages(['lines' => 'A credit note can cover up to the '.Money::format(max(0, $locked->balance())).' still owed. Refunds aren’t recorded here yet.']);
            }

            $note = CreditNote::query()->create([
                'company_id' => $company->id, 'invoice_id' => $locked->id, 'number' => 'tmp-'.Str::lower(Str::random(12)), 'issued_on' => $on->toDateString(),
                'reason' => $reason, ...$totals, 'created_by' => $by->id,
            ]);
            BillingMath::save($note, $company->id, $lines);

            $broughtBy = $locked->brought_in_by === null ? null : Partner::query()->find($locked->brought_in_by);
            $entry = $this->postings->creditNote($company, $on, $locked->client, Category::query()->findOrFail($locked->category_id), $totals['subtotal_paise'], [
                'cgst' => $totals['cgst_paise'], 'sgst' => $totals['sgst_paise'], 'igst' => $totals['igst_paise'],
            ], $broughtBy, $locked->project_id, 'Credit note against '.$locked->number.' — '.$reason, $note, $by);

            $note->update(['number' => $entry->voucher_no, 'journal_entry_id' => $entry->id]);
            $this->refresh($locked);

            return $note;
        }), 'issued_on');

        $this->closeLinkIfSettled($company, $invoice);

        return $note;
    }

    public function writeOff(Company $company, Invoice $invoice, CarbonImmutable $on, int $amount, string $reason, User $by): InvoiceWriteOff
    {
        $this->periods->assertOpen($company, [$on], 'written_off_on');

        $row = $this->periods->run(fn () => DB::transaction(function () use ($company, $invoice, $on, $amount, $reason, $by): InvoiceWriteOff {
            $locked = $this->lock($invoice);

            if ($locked->isDraft() || $locked->balance() <= 0) {
                throw ValidationException::withMessages(['amount_paise' => 'Nothing is owed on this invoice.']);
            }

            if ($amount <= 0 || $amount > $locked->balance()) {
                throw ValidationException::withMessages(['amount_paise' => 'Write off up to the '.Money::format($locked->balance()).' still owed.']);
            }

            $row = InvoiceWriteOff::query()->create([
                'company_id' => $company->id, 'invoice_id' => $locked->id, 'written_off_on' => $on->toDateString(),
                'amount_paise' => $amount, 'reason' => $reason, 'created_by' => $by->id,
            ]);

            $broughtBy = $locked->brought_in_by === null ? null : Partner::query()->find($locked->brought_in_by);
            $entry = $this->postings->writeOff($company, $on, $locked->client, $amount, $broughtBy, $locked->project_id,
                'Bad debt written off — '.$locked->number.' — '.$reason, $row, $by);
            $row->update(['journal_entry_id' => $entry->id]);
            $this->refresh($locked);

            return $row;
        }), 'written_off_on');

        $this->closeLinkIfSettled($company, $invoice);

        return $row;
    }

    public function deleteWriteOff(Company $company, InvoiceWriteOff $row, User $by): void
    {
        $this->periods->assertOpen($company, [$row->written_off_on], 'written_off_on');
        $this->periods->run(fn () => DB::transaction(function () use ($row, $by): void {
            $invoice = $this->lock($row->invoice);
            $this->reverse($row->journal_entry_id, 'Deleted — write-off on '.$invoice->number, $by);
            $row->delete();
            $this->refresh($invoice);
        }), 'written_off_on');
    }

    /** The company's default payment terms, or the client's own. */
    public function terms(Company $company, Client $client): int
    {
        return $client->payment_terms_days ?? InvoiceSettings::for($company)->payment_terms_days;
    }

    /** @return array<int, int> invoice line id → taxable value credited so far */
    public function creditedByLine(Invoice $invoice): array
    {
        $notes = CreditNote::query()->withoutGlobalScopes()->where('invoice_id', $invoice->id)->pluck('id');

        return BillingLine::query()->withoutGlobalScopes()
            ->where('lineable_type', (new CreditNote)->getMorphClass())->whereIn('lineable_id', $notes)->whereNotNull('source_line_id')
            ->groupBy('source_line_id')->selectRaw('source_line_id, SUM(taxable_paise) as credited')
            ->pluck('credited', 'source_line_id')->map(fn ($v) => (int) $v)->all();
    }

    /** Recomputes what has been received, held back, credited and written off. */
    private function refresh(Invoice $invoice): void
    {
        $payments = InvoicePayment::query()->withoutGlobalScopes()->where('invoice_id', $invoice->id);

        $invoice->forceFill([
            'received_paise' => (int) (clone $payments)->sum('amount_paise'),
            'tds_paise' => (int) (clone $payments)->sum('tds_paise'),
            'credited_paise' => (int) CreditNote::query()->withoutGlobalScopes()->where('invoice_id', $invoice->id)->sum('total_paise'),
            'written_off_paise' => (int) InvoiceWriteOff::query()->withoutGlobalScopes()->where('invoice_id', $invoice->id)->sum('amount_paise'),
        ])->save();
    }

    private function lock(Invoice $invoice): Invoice
    {
        /** @var Invoice */
        return Invoice::query()->withoutGlobalScope('company')->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

    private function reverse(?int $entryId, string $memo, User $by): void
    {
        $entry = $entryId === null ? null : JournalEntry::query()->withoutGlobalScope('company')->find($entryId);

        try {
            if ($entry !== null && ! $entry->isReversed()) {
                $this->poster->reverse($entry, memo: $memo, by: $by);
            }
        } catch (PeriodLockedException $e) {
            throw $e;
        } catch (LedgerException $e) {
            throw ValidationException::withMessages(['entry' => $e->getMessage()]);
        }
    }

    /** A settled invoice's Razorpay link is cancelled, so the client can't pay twice. Best effort. */
    private function closeLinkIfSettled(Company $company, Invoice $invoice): void
    {
        $fresh = Invoice::query()->withoutGlobalScope('company')->find($invoice->id);

        if ($fresh !== null && $fresh->payment_link_id !== null && $fresh->balance() <= 0) {
            $this->razorpay->cancel($company, $fresh);
        }
    }
}
