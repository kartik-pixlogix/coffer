<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\QuoteStatus;
use App\Mail\InvoiceMail;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceReminder;
use App\Models\InvoiceSettings;
use App\Models\Quote;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Emails invoices, quotes and payment reminders to the client's billing email, copying the CC
 * list (D170). Reminders follow the company's schedule (days from the due date); each step is
 * sent once, and after a missed day only the latest step goes, so nobody gets three at once.
 * Steps that fell before the invoice was issued are skipped.
 */
final class InvoiceMailer
{
    public function __construct(private readonly CurrentCompany $current) {}

    public function sendInvoice(Company $company, Invoice $invoice): void
    {
        if ($invoice->isDraft()) {
            throw ValidationException::withMessages(['invoice' => 'Issue the invoice before sending it.']);
        }

        $this->send($company, $invoice, null);
        $invoice->update(['sent_at' => now()]);
    }

    public function sendQuote(Company $company, Quote $quote): void
    {
        $this->send($company, $quote, null);

        if ($quote->status === QuoteStatus::Draft) {
            $quote->update(['status' => QuoteStatus::Sent, 'sent_at' => now()]);
        }
    }

    /**
     * Sends the reminders due today across companies (or one company).
     *
     * @return int how many were sent
     */
    public function remind(CarbonImmutable $today, ?Company $only = null): int
    {
        $sent = 0;
        $companies = InvoiceSettings::query()->withoutGlobalScope('company')->where('reminders_enabled', true)
            ->when($only !== null, fn ($q) => $q->where('company_id', $only?->id))->pluck('company_id');

        // Companies that never saved settings use the defaults (reminders on).
        $defaults = Invoice::query()->withoutGlobalScope('company')->where('status', 'issued')
            ->whereNotIn('company_id', InvoiceSettings::query()->withoutGlobalScope('company')->pluck('company_id'))
            ->when($only !== null, fn ($q) => $q->where('company_id', $only?->id))->distinct()->pluck('company_id');

        foreach ($companies->merge($defaults)->unique() as $companyId) {
            $company = is_numeric($companyId) ? Company::query()->find((int) $companyId) : null;

            if ($company === null || $company->archived_at !== null) {
                continue;
            }

            $sent += (int) $this->current->run($company, fn (): int => $this->remindCompany($company, $today));
        }

        return $sent;
    }

    private function remindCompany(Company $company, CarbonImmutable $today): int
    {
        $offsets = InvoiceSettings::for($company)->reminderOffsets();

        if ($offsets === []) {
            return 0;
        }

        $sent = 0;
        $earliest = $today->subDays(max($offsets));

        $invoices = Invoice::query()->where('status', 'issued')->whereNotNull('number')
            ->whereDate('due_date', '>=', $earliest->toDateString())
            ->whereDate('due_date', '<=', $today->addDays(max(0, -min($offsets)))->toDateString())
            ->with('client')->orderBy('id')->get();

        foreach ($invoices as $invoice) {
            if ($invoice->balance() <= 0 || $invoice->client->recipients() === []) {
                continue;
            }

            $done = InvoiceReminder::query()->where('invoice_id', $invoice->id)->pluck('offset_days')->all();
            $issued = $invoice->issue_date;
            $due = array_values(array_filter($offsets, fn (int $o) => ! in_array($o, $done, true)
                && $invoice->due_date->addDays($o)->lte($today)
                && $invoice->due_date->addDays($o)->gt($issued)));

            if ($due === []) {
                continue;
            }

            $latest = max($due);

            foreach ($due as $offset) {
                InvoiceReminder::query()->create(['company_id' => $company->id, 'invoice_id' => $invoice->id, 'offset_days' => $offset, 'sent_at' => now()]);
            }

            $this->send($company, $invoice, $latest);
            $invoice->update(['last_reminder_at' => now(), 'reminders_sent' => $invoice->reminders_sent + 1]);
            $sent++;
        }

        return $sent;
    }

    private function send(Company $company, Invoice|Quote $document, ?int $reminder): void
    {
        $to = $document->client->recipients();

        if ($to === []) {
            throw ValidationException::withMessages(['email' => 'Add the client’s billing email first.']);
        }

        Mail::to(array_shift($to))->cc($to)->queue(new InvoiceMail($company, $document, $reminder));
    }
}
