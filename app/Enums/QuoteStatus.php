<?php

declare(strict_types=1);

namespace App\Enums;

/** A quote's life (D167): drafted, sent, then accepted (and converted to an invoice) or declined. */
enum QuoteStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Converted = 'converted';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sent => 'Sent',
            self::Accepted => 'Accepted',
            self::Declined => 'Declined',
            self::Converted => 'Invoiced',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Sent => 'info',
            self::Accepted, self::Converted => 'pos',
            self::Declined => 'neg',
        };
    }
}
