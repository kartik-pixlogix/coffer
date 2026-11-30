<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Currency;
use NumberFormatter;

/**
 * Foreign-currency arithmetic (D171). A rate is rupees per one unit of the currency in
 * millionths ("83.25" → 83_250_000), so it is exact to six decimals; amounts are integer minor
 * units on both sides, and a conversion rounds half up to the paisa once. Never floats.
 */
final class Fx
{
    public const int SCALE = 1_000_000;

    /** A rate between ₹0.000001 and ₹10,000 per unit. */
    public const int MAX_RATE = 10_000 * self::SCALE;

    /** A foreign amount (minor units) in paise at a rate. Split so it can't overflow. */
    public static function toPaise(int $minor, int $rateMicro): int
    {
        $sign = $minor < 0 ? -1 : 1;
        $abs = abs($minor);

        return $sign * (intdiv($abs, self::SCALE) * $rateMicro + intdiv(($abs % self::SCALE) * $rateMicro + self::SCALE / 2, self::SCALE));
    }

    /** The rate a foreign amount was converted at, from what it came to in paise. */
    public static function rateOf(int $paise, int $minor): int
    {
        return $minor === 0 ? 0 : (int) round($paise * self::SCALE / $minor);
    }

    /** "83.25" / 83.25 → 83_250_000; null when it isn't a positive rate with up to six decimals. */
    public static function parseRate(mixed $value): ?int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        if (is_float($value)) {
            $value = number_format($value, 6, '.', '');
        }

        if (! is_string($value) || preg_match('/^\s*(\d{1,5})(?:\.(\d{1,6}))?\s*$/', $value, $m) !== 1) {
            return null;
        }

        $rate = (int) $m[1] * self::SCALE + (int) str_pad($m[2] ?? '', 6, '0');

        return $rate > 0 && $rate <= self::MAX_RATE ? $rate : null;
    }

    /** 83_250_000 → "83.25" (at least two decimals, up to six). */
    public static function formatRate(int $rateMicro): string
    {
        $whole = intdiv($rateMicro, self::SCALE);
        $fraction = rtrim(str_pad((string) ($rateMicro % self::SCALE), 6, '0', STR_PAD_LEFT), '0');

        return $whole.'.'.str_pad($fraction, 2, '0');
    }

    /** "$3,600.00" / "−€120.50": a foreign amount with its symbol, always two decimals. INR uses Money::format. */
    public static function format(int $minor, Currency $currency): string
    {
        if ($currency->isHome()) {
            return Money::format($minor);
        }

        $formatter = new NumberFormatter('en_IN', NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 2);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);

        return ($minor < 0 ? '−' : '').$currency->symbol().$formatter->format(abs($minor) / 100);
    }

    /** "3600.00" for exports: two decimals, no grouping. */
    public static function plain(int $minor): string
    {
        return Money::plain($minor);
    }
}
