<?php

declare(strict_types=1);

namespace App\Notifications\Events;

use App\Models\Company;
use App\Models\ComplianceItem;
use App\Notifications\CofferNotification;

/** A filing or payment is due soon, today, or overdue (D186). */
final class ComplianceDue extends CofferNotification
{
    public static function for(Company $company, ComplianceItem $item, int $days): self
    {
        $when = match (true) {
            $days > 1 => "due in {$days} days, on ".$item->due_on->format('j M'),
            $days === 1 => 'due tomorrow',
            $days === 0 => 'due today',
            default => 'overdue since '.$item->due_on->format('j M'),
        };

        return new self(
            $company->id,
            "{$item->title} ({$item->period}) is {$when}",
            "{$company->name} · {$item->authority}. Mark it done on the Compliance page once it’s filed.",
            route('compliance.index'),
        );
    }

    public function event(): string
    {
        return 'compliance.due';
    }

    public function icon(): string
    {
        return 'calendar-clock';
    }

    public function tone(): string
    {
        return 'warn';
    }

    public function linkLabel(): string
    {
        return 'Open the calendar';
    }
}
