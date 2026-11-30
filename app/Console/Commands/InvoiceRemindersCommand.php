<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Company;
use App\Services\Invoicing\InvoiceMailer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Emails the payment reminders due today on each company's schedule (D170). Each step is sent once. */
final class InvoiceRemindersCommand extends Command
{
    protected $signature = 'coffer:invoice-reminders {--date= : YYYY-MM-DD, default today} {--company= : Only this company id}';

    protected $description = 'Send invoice payment reminders';

    public function handle(InvoiceMailer $mailer): int
    {
        $date = $this->option('date');
        $today = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? CarbonImmutable::parse($date) : CarbonImmutable::today();
        $company = $this->option('company') ? Company::query()->find((int) $this->option('company')) : null;

        $this->info($mailer->remind($today, $company).' reminders sent.');

        return self::SUCCESS;
    }
}
