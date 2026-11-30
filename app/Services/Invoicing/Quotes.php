<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\CategoryKind;
use App\Enums\InvoiceStatus;
use App\Enums\QuoteStatus;
use App\Ledger\FiscalYears;
use App\Ledger\Vouchers;
use App\Models\BillingLine;
use App\Models\Category;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\User;
use App\Services\Fx\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quotes (D167): numbered QT/2026-27/0001 when saved, edited until accepted or declined, and
 * converted into a draft invoice with the same lines (priced again for today's place of
 * supply), which is then issued like any other.
 *
 * @phpstan-import-type Line from BillingMath
 */
final class Quotes
{
    public function __construct(private readonly Vouchers $vouchers, private readonly Invoices $invoices, private readonly ExchangeRates $rates) {}

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<Line>  $lines
     */
    public function save(Company $company, ?Quote $quote, array $fields, array $lines, User $by): Quote
    {
        if ($quote !== null && ! in_array($quote->status, [QuoteStatus::Draft, QuoteStatus::Sent], true)) {
            throw ValidationException::withMessages(['quote' => 'An accepted, declined or invoiced quote can’t be changed.']);
        }

        return DB::transaction(function () use ($company, $quote, $fields, $lines, $by): Quote {
            if ($quote === null) {
                $date = CarbonImmutable::parse((string) $fields['issue_date']);
                $number = $this->vouchers->nextIn($company, FiscalYears::label($company, FiscalYears::startOf($company, $date)), 'quote', 'QT')['no'];
                $quote = new Quote(['company_id' => $company->id, 'number' => $number, 'status' => QuoteStatus::Draft, 'created_by' => $by->id]);
            }

            $quote->fill($fields);
            $quote->save();
            BillingMath::save($quote, $company->id, $lines);

            return $quote;
        });
    }

    public function mark(Quote $quote, QuoteStatus $status): void
    {
        $allowed = match ($status) {
            QuoteStatus::Sent => [QuoteStatus::Draft],
            QuoteStatus::Accepted, QuoteStatus::Declined => [QuoteStatus::Draft, QuoteStatus::Sent],
            default => [],
        };

        if (! in_array($quote->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => 'This quote is already '.strtolower($quote->status->label()).'.']);
        }

        $quote->update(['status' => $status, 'sent_at' => $status === QuoteStatus::Sent ? ($quote->sent_at ?? now()) : $quote->sent_at]);
    }

    public function delete(Quote $quote): void
    {
        if ($quote->status === QuoteStatus::Converted) {
            throw ValidationException::withMessages(['quote' => 'This quote became an invoice; it stays for the record.']);
        }

        DB::transaction(function () use ($quote): void {
            BillingLine::query()->where('lineable_type', $quote->getMorphClass())->where('lineable_id', $quote->id)->delete();
            $quote->delete();
        });
    }

    /** A draft invoice dated today from the quote's lines; the quote is marked invoiced. */
    public function convert(Company $company, Quote $quote, User $by): Invoice
    {
        if ($quote->status === QuoteStatus::Converted || $quote->status === QuoteStatus::Declined) {
            throw ValidationException::withMessages(['quote' => $quote->status === QuoteStatus::Converted ? 'This quote has already been invoiced.' : 'A declined quote can’t be invoiced.']);
        }

        return DB::transaction(function () use ($company, $quote, $by): Invoice {
            $client = $quote->client;
            $supply = BillingMath::supply($company, $client);
            $today = CarbonImmutable::today();
            // A foreign-currency quote becomes an invoice at the last rate used, which the draft can change (D173).
            $rate = $quote->currency->isHome() ? null : ($this->rates->suggest($company, $quote->currency, $today) ?? $quote->exchange_rate_micro);
            $lines = array_map(fn (array $l) => BillingMath::price($l, $supply, null, $rate), BillingMath::copy($quote));
            $category = $quote->category_id ?? Category::query()->where('kind', CategoryKind::Income->value)->whereNull('archived_at')->orderBy('position')->value('id');

            if ($category === null) {
                throw ValidationException::withMessages(['quote' => 'Add an income category first (Settings › Categories).']);
            }

            $invoice = $this->invoices->saveDraft($company, null, [
                'client_id' => $client->id,
                'status' => InvoiceStatus::Draft->value,
                'supply' => $supply->value,
                'place_of_supply' => BillingMath::placeOfSupply($company, $client),
                'currency' => $quote->currency->value,
                'exchange_rate_micro' => $rate,
                'foreign_total_minor' => BillingMath::foreignTotal($lines),
                'category_id' => $category,
                'project_id' => $quote->project_id,
                'brought_in_by' => $quote->brought_in_by,
                'notes' => $quote->notes,
                'terms' => $quote->terms,
                'issue_date' => $today->toDateString(),
                'due_date' => $today->addDays($this->invoices->terms($company, $client))->toDateString(),
                'quote_id' => $quote->id,
                ...BillingMath::totals($lines),
            ], $lines, $by);

            $quote->update(['status' => QuoteStatus::Converted, 'invoice_id' => $invoice->id]);

            return $invoice;
        });
    }
}
