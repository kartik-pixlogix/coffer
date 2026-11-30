<?php

declare(strict_types=1);

namespace App\Enums;

/** Who an invoice goes to, for GST (D165): a registered business (B2B), anyone else in India (B2C), or abroad (export). */
enum ClientKind: string
{
    case Registered = 'registered';
    case Unregistered = 'unregistered';
    case Foreign = 'foreign';

    public function label(): string
    {
        return match ($this) {
            self::Registered => 'GST registered',
            self::Unregistered => 'Not registered',
            self::Foreign => 'Outside India',
        };
    }
}
