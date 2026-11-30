<?php

declare(strict_types=1);

namespace App\Services\Accountant;

use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Reports\Exports\Xlsx;
use App\Support\Csv;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The books as files an accountant's own software takes (D182): Zoho Books manual journals
 * (CSV: one row per line, grouped by voucher number) [VERIFY the column mapping in Zoho], the
 * journal as CSV, and every ledger with its opening, lines and running balance as Excel.
 */
final class BooksExport
{
    public function __construct(private readonly Xlsx $xlsx) {}

    /** Zoho Books' manual journal import: date, reference, notes, account, debit, credit. */
    public function zohoCsv(Company $company, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $out = fopen('php://temp', 'r+') ?: throw new \RuntimeException('temp');
        Csv::put($out, ['Journal Date', 'Reference Number', 'Notes', 'Account', 'Description', 'Debit', 'Credit', 'Currency']);

        foreach ($this->entries($company, $from, $to) as $entry) {
            foreach ($entry->lines as $line) {
                Csv::put($out, [
                    $entry->date->toDateString(),
                    $entry->voucher_no ?? (string) $entry->id,
                    (string) ($entry->memo ?? $entry->type->label()),
                    $line->account->name,
                    $entry->type->label(),
                    $line->debit_paise === 0 ? '' : Money::plain($line->debit_paise),
                    $line->credit_paise === 0 ? '' : Money::plain($line->credit_paise),
                    'INR',
                ]);
            }
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** The journal: one row per line with its voucher, as the Journal page exports it. */
    public function journalCsv(Company $company, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $out = fopen('php://temp', 'r+') ?: throw new \RuntimeException('temp');
        Csv::put($out, ['Voucher', 'Date', 'Type', 'Memo', 'Account code', 'Account', 'Debit', 'Credit']);

        foreach ($this->entries($company, $from, $to) as $entry) {
            foreach ($entry->lines as $line) {
                Csv::put($out, [
                    $entry->voucher_no ?? '', $entry->date->toDateString(), $entry->type->label(), (string) ($entry->memo ?? ''),
                    $line->account->code, $line->account->name,
                    $line->debit_paise === 0 ? '' : Money::plain($line->debit_paise),
                    $line->credit_paise === 0 ? '' : Money::plain($line->credit_paise),
                ]);
            }
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** @return string path of a temp .xlsx with every ledger that moved or has a balance */
    public function ledgersXlsx(Company $company, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $accounts = Account::query()->withoutGlobalScope('company')->where('company_id', $company->id)->orderBy('code')->get();
        $opening = JournalLine::query()->withoutGlobalScope('company')->where('company_id', $company->id)->whereDate('date', '<', $from->toDateString())
            ->groupBy('account_id')->selectRaw('account_id, SUM(debit_paise - credit_paise) as balance')->pluck('balance', 'account_id');
        $lines = JournalLine::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->with(['entry' => fn ($q) => $q->withoutGlobalScope('company')])
            ->orderBy('date')->orderBy('journal_entry_id')->orderBy('id')->get()->groupBy('account_id');
        $rows = [];

        foreach ($accounts as $account) {
            $balance = (int) ($opening[$account->id] ?? 0);
            $moves = $lines->get($account->id) ?? collect();

            if ($balance === 0 && $moves->isEmpty()) {
                continue;
            }

            $rows[] = [$account->code, $account->name, $from->toDateString(), '', 'Opening balance', null, null, Xlsx::money($balance)];

            foreach ($moves as $line) {
                $balance += $line->debit_paise - $line->credit_paise;
                $rows[] = [
                    $account->code, $account->name, $line->date->toDateString(), (string) ($line->entry->voucher_no ?? ''), (string) ($line->entry->memo ?? ''),
                    $line->debit_paise === 0 ? null : Xlsx::money($line->debit_paise), $line->credit_paise === 0 ? null : Xlsx::money($line->credit_paise), Xlsx::money($balance),
                ];
            }

            $rows[] = [$account->code, $account->name, $to->toDateString(), '', 'Closing balance', null, null, Xlsx::money($balance)];
        }

        return $this->xlsx->write([[
            'name' => 'Ledgers',
            'header' => ['Code', 'Account', 'Date', 'Voucher', 'Memo', 'Debit', 'Credit', 'Balance (Dr +)'],
            'rows' => $rows,
        ]]);
    }

    /** @return Collection<int, JournalEntry> */
    private function entries(Company $company, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return JournalEntry::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->with(['lines' => fn ($q) => $q->withoutGlobalScope('company')->orderBy('id')->with(['account' => fn ($a) => $a->withoutGlobalScope('company')])])
            ->orderBy('date')->orderBy('id')->get();
    }
}
