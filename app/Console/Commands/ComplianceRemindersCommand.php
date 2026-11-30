<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\ComplianceItem;
use App\Notifications\Events\ComplianceDue;
use App\Services\Compliance\ComplianceCalendar;
use App\Services\Notifications\Audience;
use App\Support\CurrentCompany;
use App\Support\Permissions\Catalog;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * The compliance calendar's daily run (D186): keeps every company's calendar made four months
 * ahead, then reminds those who see the Compliance page of what is due in 7 days, tomorrow,
 * today, and the day after it was missed: each step once, by email and in the bell (as each
 * person's notification settings say), until it is marked done.
 */
final class ComplianceRemindersCommand extends Command
{
    /** Days before the due date a reminder goes; −1 is the day after. */
    public const array STEPS = [7, 1, 0, -1];

    protected $signature = 'coffer:compliance';

    protected $description = 'Keep compliance calendars made and send due-date reminders';

    public function handle(ComplianceCalendar $calendar, Audience $audience, CurrentCompany $current): int
    {
        $today = CarbonImmutable::today();
        $sent = 0;

        Company::query()->whereNull('archived_at')->orderBy('id')->each(function (Company $company) use ($calendar, $audience, $current, $today, &$sent): void {
            $current->run($company, function () use ($company, $calendar, $audience, $today, &$sent): void {
                $calendar->sync($company, $today->subMonth(), $today->addMonths(4));
                $people = null;

                $items = ComplianceItem::query()->whereNull('done_at')
                    ->whereBetween('due_on', [$today->subDay()->toDateString(), $today->addDays(max(self::STEPS))->toDateString()])
                    ->orderBy('due_on')->get();

                foreach ($items as $item) {
                    $days = (int) $today->diffInDays($item->due_on, false);

                    // Each step once: a later (smaller) step than the last one sent.
                    if (! in_array($days, self::STEPS, true) || ($item->reminded_days !== null && $days >= $item->reminded_days)) {
                        continue;
                    }

                    $people ??= $audience->withPermission($company, Catalog::pagePermission('compliance'));

                    foreach ($people as $user) {
                        $user->notify(ComplianceDue::for($company, $item, $days));
                        $sent++;
                    }

                    $item->update(['reminded_days' => $days]);
                }
            });
        });

        $this->info("Sent {$sent} compliance reminders.");

        return self::SUCCESS;
    }
}
