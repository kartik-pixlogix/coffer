<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mail\PartnerStatementMail;
use App\Models\Company;
use App\Models\Partner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * Partner statements on the 1st (D187): last month's statement to every active partner with
 * an email address, in every company that isn't archived. Each partner gets each month once,
 * even if the command runs again.
 */
final class PartnerStatementsCommand extends Command
{
    protected $signature = 'coffer:partner-statements {--month= : YYYY-MM, last month by default}';

    protected $description = 'Email each partner their monthly statement';

    public function handle(): int
    {
        $month = is_string($this->option('month')) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->option('month')) === 1
            ? (string) $this->option('month')
            : CarbonImmutable::today()->subMonthNoOverflow()->format('Y-m');
        $sent = 0;

        Company::query()->whereNull('archived_at')->orderBy('id')->each(function (Company $company) use ($month, &$sent): void {
            Partner::query()->withoutGlobalScope('company')->where('company_id', $company->id)->whereNull('archived_at')->orderBy('position')->get()
                ->each(function (Partner $partner) use ($company, $month, &$sent): void {
                    if ($partner->email === null || ! Cache::add("partner-statement:{$partner->id}:{$month}", true, now()->addDays(40))) {
                        return;
                    }

                    Mail::to($partner->email)->queue(new PartnerStatementMail($company, $partner, $month));
                    $sent++;
                });
        });

        $this->info("Queued {$sent} partner statements for {$month}.");

        return self::SUCCESS;
    }
}
