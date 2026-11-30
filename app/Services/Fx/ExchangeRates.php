<?php

declare(strict_types=1);

namespace App\Services\Fx;

use App\Enums\Currency;
use App\Models\Company;
use App\Models\ExchangeRate;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Exchange rates (D171). Rates are typed on the document: GST values an export at the RBI
 * reference rate on the date of supply (CGST Rule 34) [VERIFY], which has no free API, so the
 * form suggests the last rate used and can fetch the ECB's rate for the day as a starting
 * point. Every rate used is remembered per company, currency and date.
 */
final class ExchangeRates
{
    public const string ECB_URL = 'https://api.frankfurter.dev/v1';

    /** The latest rate on or before a date, for the form to suggest. */
    public function suggest(Company $company, Currency $currency, CarbonImmutable $on): ?int
    {
        if ($currency->isHome()) {
            return Fx::SCALE;
        }

        $rate = ExchangeRate::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->where('currency', $currency->value)->whereDate('date', '<=', $on->toDateString())
            ->orderByDesc('date')->value('rate_micro');

        return is_numeric($rate) ? (int) $rate : null;
    }

    /** @return array<string, int|null> currency → suggested rate, for every foreign currency */
    public function suggestions(Company $company, CarbonImmutable $on): array
    {
        $out = [];

        foreach (Currency::cases() as $currency) {
            if (! $currency->isHome()) {
                $out[$currency->value] = $this->suggest($company, $currency, $on);
            }
        }

        return $out;
    }

    public function remember(Company $company, Currency $currency, CarbonImmutable $on, int $rateMicro, string $source = 'manual'): void
    {
        if ($currency->isHome() || $rateMicro <= 0) {
            return;
        }

        ExchangeRate::query()->withoutGlobalScope('company')->updateOrCreate(
            ['company_id' => $company->id, 'currency' => $currency->value, 'date' => $on->toDateString()],
            ['rate_micro' => $rateMicro, 'source' => $source],
        );
    }

    /**
     * The ECB reference rate for the day (the last working day before it, on a holiday), from
     * frankfurter.dev. Only the currency and date are sent. Null when it can't be had.
     *
     * @return array{rate: int, date: string}|null
     */
    public function fetchEcb(Company $company, Currency $currency, CarbonImmutable $on): ?array
    {
        if ($currency->isHome()) {
            return null;
        }

        try {
            $response = Http::timeout(8)->acceptJson()
                ->get(self::ECB_URL.'/'.$on->toDateString(), ['base' => $currency->value, 'symbols' => 'INR']);
        } catch (Throwable) {
            return null;
        }

        $value = $response->successful() ? $response->json('rates.INR') : null;
        $rate = is_int($value) || is_float($value) ? Fx::parseRate((float) $value) : null;
        $date = $response->json('date');

        if ($rate === null) {
            return null;
        }

        $this->remember($company, $currency, $on, $rate, 'ecb');

        return ['rate' => $rate, 'date' => is_string($date) ? $date : $on->toDateString()];
    }
}
