<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Invoicing\RecurringInvoices;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Raises the recurring invoices due today (D168), catching up any missed days. Safe to run
 * again: each series moves its next date on as it issues.
 */
final class InvoicesRecurringCommand extends Command
{
    protected $signature = 'coffer:invoices-recurring {--date= : YYYY-MM-DD, default today} {--company= : Only this company id}';

    protected $description = 'Issue recurring invoices that are due';

    public function handle(RecurringInvoices $recurring): int
    {
        $date = $this->option('date');
        $today = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::parse($date) : CarbonImmutable::today();
        $company = $this->option('company') ? Company::query()->find((int) $this->option('company')) : null;

        $issued = $recurring->run($today, $company);

        foreach ($issued as $invoice) {
            $this->line("{$invoice->number} · company {$invoice->company_id} · {$invoice->issue_date->toDateString()}");
        }

        $this->info(count($issued).' recurring '.(count($issued) === 1 ? 'invoice' : 'invoices').' issued.');

        return self::SUCCESS;
    }
}
