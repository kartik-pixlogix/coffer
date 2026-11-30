<?php

declare(strict_types=1);

namespace App\Services\Fx;

use App\Ledger\Exceptions\LedgerException;
use App\Ledger\Exceptions\PeriodLockedException;
use App\Ledger\LedgerPoster;
use App\Ledger\Postings;
use App\Models\Company;
use App\Models\FxConversion;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Services\Finance\PeriodGuard;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Selling foreign currency for rupees (D172): from a foreign-currency account to a rupee
 * account of the same side (or both the company's), so a JV's holdings stay where they were.
 * The foreign amount leaves at its average cost; what the bank paid over or under that is a
 * realised exchange gain or loss. Deleting one reverses its entry.
 */
final class Conversions
{
    public function __construct(
        private readonly Postings $postings,
        private readonly LedgerPoster $poster,
        private readonly PeriodGuard $periods,
        private readonly ForeignBalances $balances,
        private readonly ExchangeRates $rates,
    ) {}

    public function convert(Company $company, MoneyAccount $from, MoneyAccount $to, CarbonImmutable $on, int $minor, int $paise, ?string $reference, User $by): FxConversion
    {
        if ($from->currency->isHome()) {
            throw ValidationException::withMessages(['from_account_id' => 'Pick a foreign-currency account to convert from.']);
        }

        if (! $to->currency->isHome()) {
            throw ValidationException::withMessages(['to_account_id' => 'Pick a rupee account to convert into.']);
        }

        if ($from->side_id !== $to->side_id) {
            throw ValidationException::withMessages(['to_account_id' => 'Convert into an account of the same side, so the money stays with whoever holds it.']);
        }

        if ($minor <= 0 || $paise <= 0) {
            throw ValidationException::withMessages(['foreign_minor' => 'Enter the amount converted and the rupees received.']);
        }

        $this->periods->assertOpen($company, [$on], 'converted_on');

        return $this->periods->run(fn () => DB::transaction(function () use ($company, $from, $to, $on, $minor, $paise, $reference, $by): FxConversion {
            MoneyAccount::query()->whereKey($from->id)->lockForUpdate()->first();
            $held = $this->balances->of($from, $on)['foreign'];

            if ($minor > $held) {
                throw ValidationException::withMessages(['foreign_minor' => $from->name.' held '.Fx::format(max(0, $held), $from->currency).' on that date.']);
            }

            $carrying = $this->balances->carryingOf($from, $minor, $on);
            $row = FxConversion::query()->create([
                'company_id' => $company->id, 'converted_on' => $on->toDateString(), 'from_account_id' => $from->id, 'to_account_id' => $to->id,
                'foreign_minor' => $minor, 'amount_paise' => $paise, 'carrying_paise' => $carrying, 'fx_paise' => $paise - $carrying,
                'reference' => $reference, 'created_by' => $by->id,
            ]);

            try {
                $entry = $this->postings->fxConversion($company, $on, $from, $to, $minor, $paise, $carrying,
                    'Converted '.Fx::format($minor, $from->currency).' to rupees'.($reference ? " ({$reference})" : ''), $row, $by);
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['foreign_minor' => $e->getMessage()]);
            }

            $row->update(['journal_entry_id' => $entry->id]);
            $this->rates->remember($company, $from->currency, $on, Fx::rateOf($paise, $minor));

            return $row;
        }), 'converted_on');
    }

    public function delete(Company $company, FxConversion $row, User $by): void
    {
        $this->periods->assertOpen($company, [$row->converted_on], 'converted_on');
        $this->periods->run(fn () => DB::transaction(function () use ($row, $by): void {
            $entry = $row->journal_entry_id === null ? null : JournalEntry::query()->withoutGlobalScope('company')->find($row->journal_entry_id);

            try {
                if ($entry !== null && ! $entry->isReversed()) {
                    $this->poster->reverse($entry, memo: 'Deleted — currency conversion', by: $by);
                }
            } catch (PeriodLockedException $e) {
                throw $e;
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['entry' => $e->getMessage()]);
            }

            $row->delete();
        }), 'converted_on');
    }
}
