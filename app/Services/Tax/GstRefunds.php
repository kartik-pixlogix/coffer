<?php

declare(strict_types=1);

namespace App\Services\Tax;

use App\Enums\AccountRole;
use App\Ledger\Exceptions\LedgerException;
use App\Ledger\Exceptions\PeriodLockedException;
use App\Ledger\LedgerPoster;
use App\Ledger\Lines;
use App\Ledger\Period;
use App\Ledger\Postings;
use App\Models\Company;
use App\Models\GstRefund;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Services\Finance\PeriodGuard;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * IGST paid on exports and refunded (D174). An export with IGST books the tax as due back
 * from the government (role `gst_refund`); a refund received clears it. Deleting one
 * reverses its entry.
 */
final class GstRefunds
{
    public function __construct(
        private readonly Postings $postings,
        private readonly LedgerPoster $poster,
        private readonly PeriodGuard $periods,
    ) {}

    /** IGST on exports not yet refunded, as on a date. */
    public function due(Company $company, CarbonImmutable $asOf): int
    {
        return (int) Lines::in($company, Period::asOf($asOf))
            ->where('a.role', AccountRole::GstRefund->value)
            ->sum(DB::raw('l.debit_paise - l.credit_paise'));
    }

    public function record(Company $company, CarbonImmutable $on, int $amount, MoneyAccount $into, ?string $reference, User $by): GstRefund
    {
        $this->periods->assertOpen($company, [$on], 'received_on');

        return $this->periods->run(fn () => DB::transaction(function () use ($company, $on, $amount, $into, $reference, $by): GstRefund {
            $due = $this->due($company, CarbonImmutable::parse('9999-12-31'));

            if ($amount <= 0 || $amount > $due) {
                throw ValidationException::withMessages(['amount_paise' => $due > 0 ? 'Up to the '.Money::format($due).' of IGST due back.' : 'No IGST on exports is due back.']);
            }

            $refund = GstRefund::query()->create([
                'company_id' => $company->id, 'received_on' => $on->toDateString(), 'amount_paise' => $amount,
                'money_account_id' => $into->id, 'reference' => $reference, 'created_by' => $by->id,
            ]);

            try {
                $entry = $this->postings->gstRefund($company, $on, $amount, $into, 'IGST refund on exports'.($reference ? " ({$reference})" : ''), $refund, $by);
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['amount_paise' => $e->getMessage()]);
            }

            $refund->update(['journal_entry_id' => $entry->id]);

            return $refund;
        }), 'received_on');
    }

    public function delete(Company $company, GstRefund $refund, User $by): void
    {
        $this->periods->assertOpen($company, [$refund->received_on], 'received_on');
        $this->periods->run(fn () => DB::transaction(function () use ($refund, $by): void {
            $entry = $refund->journal_entry_id === null ? null : JournalEntry::query()->withoutGlobalScope('company')->find($refund->journal_entry_id);

            try {
                if ($entry !== null && ! $entry->isReversed()) {
                    $this->poster->reverse($entry, memo: 'Deleted — IGST refund', by: $by);
                }
            } catch (PeriodLockedException $e) {
                throw $e;
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['entry' => $e->getMessage()]);
            }

            $refund->delete();
        }), 'received_on');
    }
}
