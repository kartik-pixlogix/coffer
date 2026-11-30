<?php

declare(strict_types=1);

namespace App\Services\Fx;

use App\Ledger\ChartOfAccounts;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Support\Fx;
use Carbon\CarbonImmutable;

/**
 * What a foreign-currency account holds (D172): the currency it moved by on every line, and
 * the rupees it is carried at in the books. Their ratio is the average rate it was bought at,
 * which a conversion or revaluation uses as what it cost.
 */
final class ForeignBalances
{
    public function __construct(private readonly ChartOfAccounts $chart) {}

    /** @return array{foreign: int, carrying: int} */
    public function of(MoneyAccount $account, ?CarbonImmutable $asOf = null): array
    {
        $row = JournalLine::query()->withoutGlobalScope('company')
            ->where('account_id', $this->chart->money($account)->id)
            ->when($asOf !== null, fn ($q) => $q->whereDate('date', '<=', $asOf?->toDateString()))
            ->selectRaw('COALESCE(SUM(foreign_minor), 0) as foreign_total, COALESCE(SUM(debit_paise - credit_paise), 0) as carrying')
            ->first();

        return ['foreign' => (int) ($row->foreign_total ?? 0), 'carrying' => (int) ($row->carrying ?? 0)];
    }

    /** What taking `$minor` out of the account costs in rupees: all of it for the whole balance, else at the average rate. */
    public function carryingOf(MoneyAccount $account, int $minor, ?CarbonImmutable $asOf = null): int
    {
        $balance = $this->of($account, $asOf);

        if ($minor >= $balance['foreign']) {
            return $balance['carrying'];
        }

        return Fx::toPaise($minor, Fx::rateOf($balance['carrying'], $balance['foreign']));
    }
}
