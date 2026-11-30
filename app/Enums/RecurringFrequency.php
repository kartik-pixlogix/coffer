<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonImmutable;

/** How often a recurring invoice is raised (D168). */
enum RecurringFrequency: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Every month',
            self::Quarterly => 'Every quarter',
        };
    }

    /** The next issue date. Series start on day 1–28 (RecurringInvoiceRequest), so every month has that day. */
    public function after(CarbonImmutable $date): CarbonImmutable
    {
        return $date->addMonthsNoOverflow($this === self::Monthly ? 1 : 3);
    }
}
