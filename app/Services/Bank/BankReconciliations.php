<?php

declare(strict_types=1);

namespace App\Services\Bank;

use App\Ledger\ChartOfAccounts;
use App\Models\BankLine;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reconciling a money account (D179): the bank's balance on a date (the statement's running
 * balance, or typed) against the books' balance then, with what doesn't match on either side:
 * statement lines not yet matched, and entries in the books no statement line is matched to.
 * When the two balances agree it can be marked reconciled to that date, which locks the
 * account up to it (LedgerPoster refuses postings on it dated then or earlier) until the latest
 * reconciliation is undone.
 *
 * @phpstan-type Summary array{asOf: string, statement: int|null, book: int, difference: int|null, unmatched: array{count: int, in: int, out: int}, unbooked: list<array{id: int, date: string, voucher: string|null, memo: string|null, amount: int}>, lockedTo: string|null}
 */
final class BankReconciliations
{
    public function __construct(private readonly ChartOfAccounts $chart) {}

    /** @return Summary */
    public function summary(MoneyAccount $account, CarbonImmutable $asOf): array
    {
        $chartId = $this->chart->money($account)->id;
        $book = (int) JournalLine::query()->where('account_id', $chartId)->whereDate('date', '<=', $asOf->toDateString())->sum(DB::raw('debit_paise - credit_paise'));
        $statement = $this->statementBalance($account, $asOf);
        $locked = self::lockedTo($account->id);
        $from = $locked?->addDay();

        $unmatched = BankLine::query()->where('money_account_id', $account->id)->where('status', BankLine::UNMATCHED)->whereDate('date', '<=', $asOf->toDateString())
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(CASE WHEN amount_paise > 0 THEN amount_paise ELSE 0 END), 0) as money_in, COALESCE(SUM(CASE WHEN amount_paise < 0 THEN -amount_paise ELSE 0 END), 0) as money_out')
            ->first();

        // Entries on the account that no statement line accounts for (since the last reconciliation).
        $matched = BankLine::query()->where('money_account_id', $account->id)->whereNotNull('journal_entry_id')->pluck('journal_entry_id');
        $unbooked = JournalLine::query()->toBase()->where('account_id', $chartId)->whereDate('date', '<=', $asOf->toDateString())
            ->when($from !== null, fn ($q) => $q->whereDate('date', '>=', $from?->toDateString()))
            ->whereNotIn('journal_entry_id', $matched)
            ->groupBy('journal_entry_id')->selectRaw('journal_entry_id, MIN(date) as d, SUM(debit_paise - credit_paise) as amount')
            ->havingRaw('SUM(debit_paise - credit_paise) <> 0')->orderBy('d')->limit(200)->get();
        $entries = JournalEntry::query()->whereIn('id', $unbooked->pluck('journal_entry_id'))->get()->keyBy('id');

        return [
            'asOf' => $asOf->toDateString(),
            'statement' => $statement,
            'book' => $book,
            'difference' => $statement === null ? null : $statement - $book,
            'unmatched' => ['count' => (int) ($unmatched->n ?? 0), 'in' => (int) ($unmatched->money_in ?? 0), 'out' => (int) ($unmatched->money_out ?? 0)],
            'unbooked' => array_values($unbooked->map(fn ($row) => [
                'id' => (int) $row->journal_entry_id,
                'date' => (string) $row->d,
                'voucher' => $entries->get($row->journal_entry_id)?->voucher_no,
                'memo' => $entries->get($row->journal_entry_id)?->memo,
                'amount' => (int) $row->amount,
            ])->all()),
            'lockedTo' => $locked?->toDateString(),
        ];
    }

    /** The bank's balance at the end of a date, from the last imported line on or before it that shows one. */
    public function statementBalance(MoneyAccount $account, CarbonImmutable $asOf): ?int
    {
        $line = BankLine::query()->where('money_account_id', $account->id)->whereDate('date', '<=', $asOf->toDateString())->whereNotNull('balance_paise')
            ->orderByDesc('date')->orderByDesc('id')->first();

        return $line?->balance_paise;
    }

    public function reconcile(Company $company, MoneyAccount $account, CarbonImmutable $to, int $statement, User $by): BankReconciliation
    {
        return DB::transaction(function () use ($company, $account, $to, $statement, $by): BankReconciliation {
            MoneyAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            $locked = self::lockedTo($account->id);

            if ($locked !== null && $to->lte($locked)) {
                throw ValidationException::withMessages(['reconciled_to' => 'It is already reconciled to '.$locked->format('j M Y').'. Pick a later date.']);
            }

            $book = $this->summary($account, $to)['book'];

            if ($book !== $statement) {
                throw ValidationException::withMessages(['statement_paise' => 'The books show '.Money::format($book).' on '.$to->format('j M Y').', the statement '.Money::format($statement).'. Match or add the missing entries first.']);
            }

            return BankReconciliation::query()->create([
                'company_id' => $company->id, 'money_account_id' => $account->id, 'reconciled_to' => $to->toDateString(),
                'statement_paise' => $statement, 'book_paise' => $book, 'created_by' => $by->id,
            ]);
        });
    }

    /** Undoes the account's latest reconciliation, unlocking the dates it covered. */
    public function undo(BankReconciliation $reconciliation): void
    {
        $latest = BankReconciliation::query()->where('money_account_id', $reconciliation->money_account_id)->orderByDesc('reconciled_to')->orderByDesc('id')->first();

        if ($latest === null || $latest->id !== $reconciliation->id) {
            throw ValidationException::withMessages(['reconciliation' => 'Undo the latest reconciliation first.']);
        }

        $reconciliation->delete();
    }

    /** The date a money account is reconciled (and locked) to, if any. */
    public static function lockedTo(int $moneyAccountId): ?CarbonImmutable
    {
        $date = DB::table('bank_reconciliations')->where('money_account_id', $moneyAccountId)->max('reconciled_to');

        return is_string($date) ? CarbonImmutable::parse($date) : null;
    }
}
