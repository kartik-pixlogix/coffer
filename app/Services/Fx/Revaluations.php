<?php

declare(strict_types=1);

namespace App\Services\Fx;

use App\Enums\Currency;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Exceptions\LedgerException;
use App\Ledger\FiscalYears;
use App\Ledger\LedgerPoster;
use App\Ledger\Postings;
use App\Models\Account;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\FxRevaluation;
use App\Models\FxRevaluationLine;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceWriteOff;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Services\Finance\PeriodGuard;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Year-end revaluation (D175, optional; AS 11 [VERIFY]). On a financial year's last day,
 * every open foreign-currency invoice and foreign-currency account is restated at the
 * closing rate: Dr/Cr the receivable or the account, with the net to exchange gain or loss.
 * The entry is reversed on the next day, so the new year settles invoices at what they were
 * booked at and the gain or loss is realised when the money arrives. Undoing one (while both
 * years are open) posts the opposite of both entries.
 *
 * @phpstan-type Row array{invoiceId: int|null, moneyAccountId: int|null, label: string, currency: string, foreign: int, carrying: int, rate: int|null, restated: int|null, adjustment: int}
 */
final class Revaluations
{
    public function __construct(
        private readonly Postings $postings,
        private readonly LedgerPoster $poster,
        private readonly PeriodGuard $periods,
        private readonly FiscalYears $years,
        private readonly ForeignBalances $balances,
        private readonly ChartOfAccounts $chart,
        private readonly ExchangeRates $rates,
    ) {}

    /**
     * What is open in a foreign currency on a date, and what each would be restated by.
     *
     * @param  array<string, int>  $rates  currency → closing rate (millionths)
     * @return list<Row>
     */
    public function preview(Company $company, CarbonImmutable $on, array $rates = []): array
    {
        $rows = [];

        foreach ($this->openInvoices($company, $on) as [$invoice, $foreign, $carrying]) {
            $rows[] = $this->row($invoice->id, null, ($invoice->number ?? 'Invoice').' · '.$invoice->client->name, $invoice->currency, $foreign, $carrying, $rates);
        }

        $accounts = MoneyAccount::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->where('currency', '!=', Currency::INR->value)->orderBy('position')->orderBy('id')->get();

        foreach ($accounts as $account) {
            $balance = $this->balances->of($account, $on);

            if ($balance['foreign'] !== 0 || $balance['carrying'] !== 0) {
                $rows[] = $this->row(null, $account->id, $account->name, $account->currency, $balance['foreign'], $balance['carrying'], $rates);
            }
        }

        return $rows;
    }

    /** @param array<string, int> $rates */
    public function run(Company $company, CarbonImmutable $on, array $rates, User $by): FxRevaluation
    {
        $year = $this->years->forDate($company, $on);

        if (! $on->isSameDay($year->ends_on)) {
            throw ValidationException::withMessages(['revalued_on' => 'Revalue on the last day of a financial year ('.$year->ends_on->format('j M Y').').']);
        }

        $next = $on->addDay();
        $this->periods->assertOpen($company, [$on, $next], 'revalued_on');

        return $this->periods->run(fn () => DB::transaction(function () use ($company, $on, $next, $rates, $by): FxRevaluation {
            if (FxRevaluation::query()->withoutGlobalScope('company')->where('company_id', $company->id)->whereDate('revalued_on', $on->toDateString())->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['revalued_on' => 'This year end has already been revalued. Undo it first to run it again.']);
            }

            $rows = $this->preview($company, $on, $rates);
            $missing = array_values(array_unique(array_map(fn (array $r) => $r['currency'], array_filter($rows, fn (array $r) => $r['rate'] === null))));

            if ($missing !== []) {
                throw ValidationException::withMessages(['rates' => 'Enter the closing rate for '.implode(', ', $missing).'.']);
            }

            $rows = array_values(array_filter($rows, fn (array $r) => $r['adjustment'] !== 0));

            if ($rows === []) {
                throw ValidationException::withMessages(['rates' => 'Nothing changes at these rates.']);
            }

            $revaluation = FxRevaluation::query()->create([
                'company_id' => $company->id, 'revalued_on' => $on->toDateString(), 'reversed_on' => $next->toDateString(),
                'net_paise' => array_sum(array_column($rows, 'adjustment')), 'created_by' => $by->id,
            ]);

            foreach ($rows as $r) {
                FxRevaluationLine::query()->create([
                    'company_id' => $company->id, 'fx_revaluation_id' => $revaluation->id, 'invoice_id' => $r['invoiceId'], 'money_account_id' => $r['moneyAccountId'],
                    'currency' => $r['currency'], 'foreign_minor' => $r['foreign'], 'rate_micro' => (int) $r['rate'], 'carrying_paise' => $r['carrying'], 'adjustment_paise' => $r['adjustment'],
                ]);
                $this->rates->remember($company, Currency::from($r['currency']), $on, (int) $r['rate']);
            }

            try {
                $entry = $this->postings->fxRevaluation($company, $on, $this->adjustments($revaluation), 'Foreign balances restated at closing rates', $revaluation, $by);
                $reversal = $this->poster->reverse($entry, $next, 'Reversal of the year-end exchange revaluation', $by);
            } catch (LedgerException $e) {
                throw ValidationException::withMessages(['revalued_on' => $e->getMessage()]);
            }

            $revaluation->update(['journal_entry_id' => $entry->id, 'reversal_entry_id' => $reversal->id]);

            return $revaluation;
        }), 'revalued_on');
    }

    public function undo(Company $company, FxRevaluation $revaluation, User $by): void
    {
        $this->periods->assertOpen($company, [$revaluation->revalued_on, $revaluation->reversed_on], 'revalued_on');
        $this->periods->run(fn () => DB::transaction(function () use ($company, $revaluation, $by): void {
            $lines = $this->adjustments($revaluation);
            $flipped = array_map(fn (array $l) => [...$l, 'adjustment' => -$l['adjustment']], $lines);

            $this->postings->fxRevaluation($company, $revaluation->revalued_on, $flipped, 'Undone — year-end exchange revaluation', $revaluation, $by);
            $this->postings->fxRevaluation($company, $revaluation->reversed_on, $lines, 'Undone — reversal of the year-end exchange revaluation', $revaluation, $by);
            $revaluation->delete();
        }), 'revalued_on');
    }

    /**
     * Each open foreign-currency invoice on a date: what is still owed in its currency, and
     * the rupees it is carried at on the receivable.
     *
     * @return list<array{0: Invoice, 1: int, 2: int}>
     */
    public function openInvoices(Company $company, CarbonImmutable $on): array
    {
        $date = $on->toDateString();
        $sum = fn (string $model, string $dateColumn, string $foreign) => $model::query()->withoutGlobalScope('company')
            ->where('company_id', $company->id)->whereDate($dateColumn, '<=', $date)->groupBy('invoice_id')
            ->selectRaw("invoice_id, COALESCE(SUM({$foreign}), 0) as foreign_total, COALESCE(SUM(settled_paise), 0) as settled")->get()->keyBy('invoice_id');

        $parts = [
            $sum(InvoicePayment::class, 'received_on', 'foreign_minor'),
            $sum(CreditNote::class, 'issued_on', 'foreign_total_minor'),
            $sum(InvoiceWriteOff::class, 'written_off_on', 'foreign_minor'),
        ];

        $out = [];
        $invoices = Invoice::query()->withoutGlobalScope('company')->where('company_id', $company->id)->where('status', 'issued')
            ->where('currency', '!=', Currency::INR->value)->whereDate('issue_date', '<=', $date)->with('client:id,name')->orderBy('issue_date')->orderBy('id')->get();

        foreach ($invoices as $invoice) {
            $foreign = (int) $invoice->foreign_total_minor;
            $carrying = $invoice->payable_paise;

            foreach ($parts as $part) {
                $row = $part->get($invoice->id);
                $foreign -= (int) ($row->foreign_total ?? 0);
                $carrying -= (int) ($row->settled ?? 0);
            }

            if ($foreign !== 0 || $carrying !== 0) {
                $out[] = [$invoice, $foreign, $carrying];
            }
        }

        return $out;
    }

    /** @return array<int, int> invoice id → revaluation adjustment in force on a date (between the year end and its reversal) */
    public function adjustmentsOn(Company $company, CarbonImmutable $on): array
    {
        return FxRevaluationLine::query()->withoutGlobalScope('company')
            ->join('fx_revaluations as r', 'r.id', '=', 'fx_revaluation_lines.fx_revaluation_id')
            ->where('fx_revaluation_lines.company_id', $company->id)->whereNotNull('fx_revaluation_lines.invoice_id')
            ->whereDate('r.revalued_on', '<=', $on->toDateString())->whereDate('r.reversed_on', '>', $on->toDateString())
            ->groupBy('fx_revaluation_lines.invoice_id')
            ->selectRaw('fx_revaluation_lines.invoice_id as invoice_id, SUM(fx_revaluation_lines.adjustment_paise) as adjustment')
            ->pluck('adjustment', 'invoice_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * A revaluation's lines as postings: the account each adjusts.
     *
     * @return list<array{account: Account, moneyAccount: MoneyAccount|null, adjustment: int}>
     */
    private function adjustments(FxRevaluation $revaluation): array
    {
        $out = [];

        foreach ($revaluation->lines()->get() as $line) {
            if ($line->invoice_id !== null) {
                $invoice = Invoice::query()->withoutGlobalScope('company')->with('client')->findOrFail($line->invoice_id);
                $out[] = ['account' => $this->chart->receivable($invoice->client), 'moneyAccount' => null, 'adjustment' => $line->adjustment_paise];
            } else {
                $account = MoneyAccount::query()->withoutGlobalScope('company')->findOrFail($line->money_account_id);
                $out[] = ['account' => $this->chart->money($account), 'moneyAccount' => $account, 'adjustment' => $line->adjustment_paise];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, int>  $rates
     * @return Row
     */
    private function row(?int $invoiceId, ?int $accountId, string $label, Currency $currency, int $foreign, int $carrying, array $rates): array
    {
        $rate = $rates[$currency->value] ?? null;
        $restated = $rate === null ? null : Fx::toPaise($foreign, $rate);

        return [
            'invoiceId' => $invoiceId, 'moneyAccountId' => $accountId, 'label' => $label, 'currency' => $currency->value,
            'foreign' => $foreign, 'carrying' => $carrying, 'rate' => $rate, 'restated' => $restated, 'adjustment' => $restated === null ? 0 : $restated - $carrying,
        ];
    }

    /** The journal entry a revaluation posted, if any. */
    public function entry(FxRevaluation $revaluation): ?JournalEntry
    {
        return $revaluation->journal_entry_id === null ? null : JournalEntry::query()->withoutGlobalScope('company')->find($revaluation->journal_entry_id);
    }
}
