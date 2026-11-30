<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The currencies a client can be billed in and a bank account can hold (D171). The books stay
 * in INR; every currency here has two decimals, so a foreign amount is kept in its minor unit
 * (cents, pence…) the way rupees are kept in paise.
 */
enum Currency: string
{
    case INR = 'INR';
    case USD = 'USD';
    case EUR = 'EUR';
    case GBP = 'GBP';
    case AUD = 'AUD';
    case CAD = 'CAD';
    case SGD = 'SGD';
    case AED = 'AED';
    case CHF = 'CHF';

    public function label(): string
    {
        return match ($this) {
            self::INR => 'Indian rupee',
            self::USD => 'US dollar',
            self::EUR => 'Euro',
            self::GBP => 'British pound',
            self::AUD => 'Australian dollar',
            self::CAD => 'Canadian dollar',
            self::SGD => 'Singapore dollar',
            self::AED => 'UAE dirham',
            self::CHF => 'Swiss franc',
        };
    }

    public function symbol(): string
    {
        return match ($this) {
            self::INR => '₹',
            self::USD => '$',
            self::EUR => '€',
            self::GBP => '£',
            self::AUD => 'A$',
            self::CAD => 'C$',
            self::SGD => 'S$',
            self::AED => 'AED ',
            self::CHF => 'CHF ',
        };
    }

    public function isHome(): bool
    {
        return $this === self::INR;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(bool $foreignOnly = false): array
    {
        return array_values(array_map(
            fn (self $c) => ['value' => $c->value, 'label' => $c->value.' — '.$c->label()],
            array_filter(self::cases(), fn (self $c) => ! $foreignOnly || ! $c->isHome()),
        ));
    }
}
