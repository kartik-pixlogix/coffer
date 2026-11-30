<?php

declare(strict_types=1);

namespace App\Services\Bank;

use App\Actions\Expenses\ExpenseData;
use App\Actions\Expenses\PayerInput;
use App\Actions\Expenses\RecordExpense;
use App\Actions\Income\IncomeData;
use App\Actions\Income\RecordIncome;
use App\Enums\AttributionMode;
use App\Enums\CategoryKind;
use App\Enums\InvoiceStatus;
use App\Enums\PayerMode;
use App\Enums\PayerType;
use App\Enums\PaymentMethod;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Exceptions\LedgerException;
use App\Ledger\Postings;
use App\Models\BankLine;
use App\Models\Category;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Services\Finance\PeriodGuard;
use App\Services\Invoicing\Invoices;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Matching statement lines to the books (D177). For an unmatched line it suggests entries
 * already posted on the account for the same amount within a week, open invoices it could pay
 * (same amount owed, or the invoice number or client in the narration), a transfer when another
 * of the same side's accounts has the opposite line, and the rule it matched. A line is then
 * matched to an entry, or turned into a new one (an expense paid from the account, income into
 * it, a receipt against an invoice, a transfer), or ignored; unmatching only unlinks it (an
 * entry it made stays, and is changed or deleted on its own page).
 *
 * @phpstan-type Suggestion array{kind: 'entry'|'invoice'|'transfer'|'rule', id: int|null, label: string, detail: string|null}
 */
final class BankMatching
{
    private const int WINDOW_DAYS = 7;

    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly Postings $postings,
        private readonly PeriodGuard $periods,
        private readonly RecordExpense $expenses,
        private readonly RecordIncome $income,
        private readonly Invoices $invoices,
    ) {}

    /** @return list<Suggestion> */
    public function suggest(BankLine $line): array
    {
        if ($line->status !== BankLine::UNMATCHED) {
            return [];
        }

        $line->loadMissing('rule.category');
        $out = [];

        foreach ($this->entries($line) as $entry) {
            $out[] = ['kind' => 'entry', 'id' => $entry->id, 'label' => ($entry->voucher_no ?? 'Entry').' · '.$entry->type->label(), 'detail' => $entry->date->format('j M').($entry->memo ? ' · '.$entry->memo : '')];
        }

        if ($line->amount_paise > 0) {
            foreach ($this->invoicesFor($line) as $invoice) {
                $out[] = ['kind' => 'invoice', 'id' => $invoice->id, 'label' => 'Receipt for '.$invoice->number, 'detail' => $invoice->client->name.' · '.Money::format($invoice->balance()).' owed'];
            }
        }

        if (($other = $this->counterpart($line)) !== null) {
            $out[] = ['kind' => 'transfer', 'id' => $other->money_account_id, 'label' => ($line->amount_paise < 0 ? 'Transfer to ' : 'Transfer from ').$other->moneyAccount->name, 'detail' => $other->date->format('j M').' on that account'];
        }

        if ($line->rule !== null && $line->rule->action !== 'ignore') {
            $out[] = ['kind' => 'rule', 'id' => $line->rule->id, 'label' => ($line->rule->action === 'expense' ? 'Expense' : 'Income').($line->rule->category ? ' · '.$line->rule->category->name : ''), 'detail' => 'Rule “'.$line->rule->name.'”'];
        }

        return $out;
    }

    /** Matches a line to an entry already in the books on its account, for the same amount. */
    public function match(BankLine $line, JournalEntry $entry, User $by): void
    {
        $this->assertOpen($line);
        $moved = $this->movement($line->money_account_id, $entry->id);

        if ($moved !== $line->amount_paise) {
            throw ValidationException::withMessages(['entry' => 'That entry moved '.Money::format($moved).' on this account, not '.Money::format($line->amount_paise).'.']);
        }

        if (BankLine::query()->where('journal_entry_id', $entry->id)->where('money_account_id', $line->money_account_id)->whereKeyNot($line->id)->exists()) {
            throw ValidationException::withMessages(['entry' => 'That entry is already matched to another statement line.']);
        }

        $this->link($line, $entry->id, null, null, $by);
    }

    /** A new expense paid from the account (posted as approved). */
    public function expense(Company $company, BankLine $line, int $categoryId, ?string $description, User $by): void
    {
        $this->assertOpen($line);

        if ($line->amount_paise >= 0) {
            throw ValidationException::withMessages(['line' => 'Money came in on this line: record it as income.']);
        }

        $category = Category::query()->where('kind', CategoryKind::Expense->value)->whereNull('archived_at')->find($categoryId)
            ?? throw ValidationException::withMessages(['category_id' => 'Pick an active expense category.']);

        DB::transaction(function () use ($company, $line, $category, $description, $by): void {
            $amount = -$line->amount_paise;
            $expense = $this->periods->run(fn () => $this->expenses->submit($company, new ExpenseData(
                description: mb_substr($description ?? $line->narration, 0, 160),
                amountPaise: $amount,
                spentOn: $line->date,
                categoryId: $category->id,
                newCategory: null,
                projectId: null,
                billable: false,
                notes: 'From the bank statement'.($line->reference ? ' · '.$line->reference : ''),
                mode: PayerMode::Company,
                payers: [new PayerInput(PayerType::Company, null, null, $line->money_account_id, $amount)],
                tax: null,
            ), $by), 'line');
            $this->periods->run(fn () => $this->expenses->approve($company, $expense, $by), 'line');
            $this->link($line, $this->entryOf($expense), $expense, null, $by);
        });
    }

    /** New income into the account. */
    public function income(Company $company, BankLine $line, int $categoryId, ?int $broughtInBy, ?string $source, User $by): void
    {
        $this->assertOpen($line);

        if ($line->amount_paise <= 0) {
            throw ValidationException::withMessages(['line' => 'Money went out on this line: record it as an expense.']);
        }

        $category = Category::query()->where('kind', CategoryKind::Income->value)->whereNull('archived_at')->find($categoryId)
            ?? throw ValidationException::withMessages(['category_id' => 'Pick an active income category.']);

        if ($broughtInBy === null && $company->attribution_mode !== AttributionMode::JvPooled) {
            throw ValidationException::withMessages(['brought_in_by' => 'Pick the partner who brought it in.']);
        }

        DB::transaction(function () use ($company, $line, $category, $broughtInBy, $source, $by): void {
            $income = $this->periods->run(fn () => $this->income->create($company, new IncomeData(
                source: mb_substr($source ?? $line->narration, 0, 160),
                amountPaise: $line->amount_paise,
                receivedOn: $line->date,
                categoryId: $category->id,
                broughtInBy: $broughtInBy,
                moneyAccountId: $line->money_account_id,
                receivedBy: null,
                projectId: null,
                notes: 'From the bank statement'.($line->reference ? ' · '.$line->reference : ''),
            ), $by), 'line');
            $this->link($line, $this->entryOf($income), $income, null, $by);
        });
    }

    /** A receipt against an open rupee invoice, for the line's amount. */
    public function receipt(Company $company, BankLine $line, Invoice $invoice, User $by): void
    {
        $this->assertOpen($line);

        if ($line->amount_paise <= 0) {
            throw ValidationException::withMessages(['line' => 'Only money in can pay an invoice.']);
        }

        DB::transaction(function () use ($company, $line, $invoice, $by): void {
            $account = MoneyAccount::query()->findOrFail($line->money_account_id);
            $payment = $this->invoices->receive($company, $invoice->load('client'), $line->date, $line->amount_paise, 0, null, $account,
                PaymentMethod::Bank, $line->reference !== null ? mb_substr($line->reference, 0, 64) : null, $by);
            $this->link($line, $payment->journal_entry_id, $payment, null, $by);
        });
    }

    /**
     * Money moved between two of the company's rupee accounts held by the same side (or both the
     * company's). The other account's matching line, if imported, is matched too.
     */
    public function transfer(Company $company, BankLine $line, MoneyAccount $other, User $by): void
    {
        $this->assertOpen($line);
        $account = MoneyAccount::query()->findOrFail($line->money_account_id);

        if ($other->id === $account->id || ! $other->currency->isHome() || $other->side_id !== $account->side_id) {
            throw ValidationException::withMessages(['money_account_id' => 'Pick another rupee account held by the same side. Money between sides is a settlement transfer.']);
        }

        DB::transaction(function () use ($company, $line, $account, $other, $by): void {
            [$from, $to] = $line->amount_paise < 0 ? [$account, $other] : [$other, $account];

            try {
                $entry = $this->periods->run(fn () => $this->postings->transfer($company, $line->date, $from, $to, abs($line->amount_paise),
                    'Transfer from '.$from->name.' to '.$to->name.($line->reference ? ' ('.$line->reference.')' : ''), $line, $by), 'line');
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['line' => $e->getMessage()]);
            }

            $this->link($line, $entry->id, null, null, $by);

            $counterpart = $this->counterpart($line, $other->id);

            if ($counterpart !== null) {
                $this->link($counterpart, $entry->id, null, null, $by);
            }
        });
    }

    public function ignore(BankLine $line, User $by): void
    {
        $this->assertOpen($line);
        $line->update(['status' => BankLine::IGNORED, 'matched_by' => $by->id, 'matched_at' => now()]);
    }

    /** Back to unmatched. An entry the line made stays in the books. */
    public function unmatch(BankLine $line): void
    {
        $line->update(['status' => BankLine::UNMATCHED, 'journal_entry_id' => null, 'record_type' => null, 'record_id' => null, 'matched_by' => null, 'matched_at' => null]);
    }

    /**
     * Every unmatched line tagged with an expense or income rule becomes that entry.
     *
     * @return int how many
     */
    public function applyRules(Company $company, MoneyAccount $account, User $by): int
    {
        $done = 0;
        $lines = BankLine::query()->where('money_account_id', $account->id)->where('status', BankLine::UNMATCHED)->whereNotNull('bank_rule_id')
            ->with('rule')->orderBy('date')->orderBy('id')->get();

        foreach ($lines as $line) {
            $rule = $line->rule;

            if ($rule === null || $rule->category_id === null) {
                continue;
            }

            if ($rule->action === 'expense' && $line->amount_paise < 0) {
                $this->expense($company, $line, $rule->category_id, null, $by);
                $done++;
            } elseif ($rule->action === 'income' && $line->amount_paise > 0 && ($rule->partner_id !== null || $company->attribution_mode === AttributionMode::JvPooled)) {
                $this->income($company, $line, $rule->category_id, $rule->partner_id, null, $by);
                $done++;
            }
        }

        return $done;
    }

    /**
     * Entries on the account for the line's amount within a week, not reversed and not already matched.
     *
     * @return list<JournalEntry>
     */
    private function entries(BankLine $line): array
    {
        $account = MoneyAccount::query()->find($line->money_account_id);

        if ($account === null) {
            return [];
        }

        $chartId = $this->chart->money($account)->id;
        $taken = BankLine::query()->where('money_account_id', $line->money_account_id)->whereNotNull('journal_entry_id')->pluck('journal_entry_id');

        $ids = JournalLine::query()->where('account_id', $chartId)
            ->whereBetween('date', [$line->date->subDays(self::WINDOW_DAYS)->toDateString(), $line->date->addDays(self::WINDOW_DAYS)->toDateString()])
            ->whereNotIn('journal_entry_id', $taken)
            ->groupBy('journal_entry_id')
            ->havingRaw('SUM(debit_paise - credit_paise) = ?', [$line->amount_paise])
            ->pluck('journal_entry_id');

        return array_values(JournalEntry::query()->whereIn('id', $ids)->whereNull('reversed_by_id')->whereNull('reverses_id')->get()
            ->sortBy(fn (JournalEntry $e) => abs($e->date->diffInDays($line->date)))->take(3)->all());
    }

    /** @return list<Invoice> open rupee invoices the line could pay */
    private function invoicesFor(BankLine $line): array
    {
        $narration = mb_strtolower($line->narration);

        return array_values(Invoice::query()->where('status', InvoiceStatus::Issued->value)->where('currency', 'INR')
            ->whereRaw('payable_paise - settled_paise > 0')->with('client:id,name')->orderBy('due_date')->limit(200)->get()
            ->filter(fn (Invoice $i) => $i->balance() === $line->amount_paise
                || ($i->number !== null && str_contains($narration, mb_strtolower($i->number)))
                || (mb_strlen($i->client->name) >= 4 && str_contains($narration, mb_strtolower($i->client->name)) && $i->balance() >= $line->amount_paise))
            ->take(3)->all());
    }

    /** The same side's other rupee account with the opposite unmatched line within three days. */
    private function counterpart(BankLine $line, ?int $accountId = null): ?BankLine
    {
        $account = MoneyAccount::query()->find($line->money_account_id);

        if ($account === null) {
            return null;
        }

        $accounts = MoneyAccount::query()->where('currency', 'INR')->whereKeyNot($account->id)
            ->when($accountId !== null, fn ($q) => $q->whereKey($accountId))
            ->where(fn ($q) => $account->side_id === null ? $q->whereNull('side_id') : $q->where('side_id', $account->side_id))->pluck('id');

        return BankLine::query()->with('moneyAccount')->whereIn('money_account_id', $accounts)->where('status', BankLine::UNMATCHED)
            ->where('amount_paise', -$line->amount_paise)
            ->whereBetween('date', [$line->date->subDays(3)->toDateString(), $line->date->addDays(3)->toDateString()])
            ->orderBy('date')->first();
    }

    /** What an entry moved on the line's account (debits − credits). */
    private function movement(int $moneyAccountId, int $entryId): int
    {
        $account = MoneyAccount::query()->findOrFail($moneyAccountId);

        return (int) JournalLine::query()->where('journal_entry_id', $entryId)->where('account_id', $this->chart->money($account)->id)
            ->sum(DB::raw('debit_paise - credit_paise'));
    }

    private function entryOf(Model $record): int
    {
        $id = JournalEntry::query()->where('source_type', $record->getMorphClass())->where('source_id', $record->getKey())
            ->whereNull('reverses_id')->whereNull('reversed_by_id')->latest('id')->value('id');

        return is_numeric($id) ? (int) $id : throw ValidationException::withMessages(['line' => 'The new entry wasn’t posted.']);
    }

    private function link(BankLine $line, ?int $entryId, ?Model $record, ?int $ruleId, User $by): void
    {
        $line->update([
            'status' => BankLine::MATCHED, 'journal_entry_id' => $entryId,
            'record_type' => $record?->getMorphClass(), 'record_id' => $record?->getKey(),
            'bank_rule_id' => $ruleId ?? $line->bank_rule_id, 'matched_by' => $by->id, 'matched_at' => now(),
        ]);
    }

    private function assertOpen(BankLine $line): void
    {
        if ($line->status !== BankLine::UNMATCHED) {
            throw ValidationException::withMessages(['line' => 'This line is already matched or ignored. Unmatch it first.']);
        }
    }
}
