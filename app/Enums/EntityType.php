<?php

declare(strict_types=1);

namespace App\Enums;

/** What kind of entity a company is (D185): it decides its ROC and income-tax filings. */
enum EntityType: string
{
    case PrivateLimited = 'pvt_ltd';
    case Llp = 'llp';
    case Partnership = 'partnership';
    case Proprietorship = 'proprietorship';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::PrivateLimited => 'Private limited company',
            self::Llp => 'Limited liability partnership (LLP)',
            self::Partnership => 'Partnership firm or JV',
            self::Proprietorship => 'Proprietorship',
            self::Other => 'Other (no ROC filings)',
        };
    }
}
