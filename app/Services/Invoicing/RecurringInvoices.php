<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\InvoiceStatus;
use App\Models\BillingLine;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Retainers (D168). `coffer:invoices-recurring` runs each morning: every active recurring
 * invoice whose next date has come raises an invoice dated that day, priced for the client's
 * place of supply then, issues it and (with "Email automatically") sends it, then moves the
 * date on. A missed run catches up, at most a year of invoices at a time. Each series is
 * locked while it runs, so two runs can't both raise the same month.
 *
 * @phpstan-import-type Line from BillingMath
 */
final class RecurringInvoices
{
    private const int CATCH_UP = 12;

    public function __construct(
        private readonly Invoices $invoices,
        private readonly InvoiceMailer $mailer,
        private readonly CurrentCompany $current,
    ) {}

    /**
     * @param  array<string, mixed>  $fields
     * @param  list<Line>  $lines
     */
    public function save(Company $company, ?RecurringInvoice $recurring, array $fields, array $lines, User $by): RecurringInvoice
    {
        return DB::transaction(function () use ($company, $recurring, $fields, $lines, $by): RecurringInvoice {
            $recurring ??= new RecurringInvoice(['company_id' => $company->id, 'created_by' => $by->id]);
            $recurring->fill($fields);
            $recurring->save();
            BillingMath::save($recurring, $company->id, $lines);

            return $recurring;
        });
    }

    public function delete(RecurringInvoice $recurring): void
    {
        DB::transaction(function () use ($recurring): void {
            BillingLine::query()->where('lineable_type', $recurring->getMorphClass())->where('lineable_id', $recurring->id)->delete();
            $recurring->delete();
        });
    }

    /**
     * Raises everything due up to `$today` across companies (or one company).
     *
     * @return list<Invoice> the invoices issued
     */
    public function run(CarbonImmutable $today, ?Company $only = null): array
    {
        $issued = [];
        $due = RecurringInvoice::query()->withoutGlobalScope('company')
            ->where('active', true)->whereDate('next_issue_on', '<=', $today->toDateString())
            ->when($only !== null, fn ($q) => $q->where('company_id', $only?->id))
            ->orderBy('id')->pluck('id', 'id');

        foreach ($due as $id) {
            $recurring = is_numeric($id) ? RecurringInvoice::query()->withoutGlobalScope('company')->find((int) $id) : null;
            $company = $recurring === null ? null : Company::query()->find($recurring->company_id);

            if ($recurring === null || $company === null || $company->archived_at !== null) {
                continue;
            }

            try {
                $issued = [...$issued, ...$this->current->run($company, fn (): array => $this->raise($company, $recurring, $today))];
            } catch (Throwable $e) {
                Log::error('Recurring invoice failed', ['recurring' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $issued;
    }

    /** @return list<Invoice> */
    private function raise(Company $company, RecurringInvoice $series, CarbonImmutable $today): array
    {
        $issued = [];

        for ($i = 0; $i < self::CATCH_UP; $i++) {
            $invoice = DB::transaction(function () use ($company, $series, $today): ?Invoice {
                /** @var RecurringInvoice $locked */
                $locked = RecurringInvoice::query()->whereKey($series->id)->lockForUpdate()->firstOrFail();
                $date = $locked->next_issue_on;

                if (! $locked->active || $date->gt($today)) {
                    return null;
                }

                if ($locked->ends_on !== null && $date->gt($locked->ends_on)) {
                    $locked->update(['active' => false]);

                    return null;
                }

                $client = $locked->client;
                $supply = BillingMath::supply($company, $client);
                $lines = array_map(fn (array $l) => BillingMath::price($l, $supply), BillingMath::copy($locked));
                $by = User::query()->find($locked->created_by) ?? throw ValidationException::withMessages(['recurring' => 'Its creator is gone.']);

                $draft = $this->invoices->saveDraft($company, null, [
                    'client_id' => $client->id,
                    'status' => InvoiceStatus::Draft->value,
                    'supply' => $supply->value,
                    'place_of_supply' => BillingMath::placeOfSupply($company, $client),
                    'category_id' => $locked->category_id,
                    'project_id' => $locked->project_id,
                    'brought_in_by' => $locked->brought_in_by,
                    'notes' => $locked->notes,
                    'terms' => $locked->terms,
                    'issue_date' => $date->toDateString(),
                    'due_date' => $date->addDays($locked->payment_terms_days ?? $this->invoices->terms($company, $client))->toDateString(),
                    'recurring_invoice_id' => $locked->id,
                    ...BillingMath::totals($lines),
                ], $lines, $by);

                $invoice = $this->invoices->issue($company, $draft, $by);
                $next = $locked->frequency->after($date);
                $locked->update([
                    'last_issued_on' => $date->toDateString(),
                    'next_issue_on' => $next->toDateString(),
                    'active' => $locked->ends_on === null || $next->lte($locked->ends_on),
                ]);

                return $invoice;
            });

            if ($invoice === null) {
                break;
            }

            if ($series->auto_send && $invoice->client->email !== null) {
                $this->mailer->sendInvoice($company, $invoice);
            }

            $issued[] = $invoice;
        }

        return $issued;
    }
}
