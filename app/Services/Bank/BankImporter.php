<?php

declare(strict_types=1);

namespace App\Services\Bank;

use App\Models\BankLine;
use App\Models\BankRule;
use App\Models\BankStatement;
use App\Models\Company;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Services\Security\FieldCrypto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Bringing a statement in (D176): upload → check the columns → preview → import. The upload is
 * kept as a draft (rows sealed) so the mapping can be changed; importing adds the lines that
 * aren't already in (each line's fingerprint is a keyed hash of the account, date, amount,
 * balance, narration and how many identical lines came before it in the file, so the same
 * statement or an overlapping one never adds a line twice), tags lines with the first rule
 * that matches, ignores those whose rule says so, and forgets the file's rows.
 *
 * @phpstan-import-type Parsed from StatementParser
 * @phpstan-import-type Problem from StatementParser
 *
 * @phpstan-type Previewed array{row: int, date: string, valueDate: string|null, narration: string, reference: string|null, amount: int, balance: int|null, duplicate: bool}
 */
final class BankImporter
{
    public function __construct(private readonly FieldCrypto $crypto) {}

    public function upload(Company $company, MoneyAccount $account, UploadedFile $file, User $by): BankStatement
    {
        if (! $account->currency->isHome()) {
            throw ValidationException::withMessages(['money_account_id' => 'Statements can be imported into rupee accounts only for now.']);
        }

        try {
            $read = StatementFile::read((string) $file->getRealPath(), $file->getClientOriginalName());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $layout = StatementLayout::detect($read->rows);

        return BankStatement::query()->create([
            'company_id' => $company->id,
            'money_account_id' => $account->id,
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 160),
            'bank' => $layout->bank ?? 'Other',
            'status' => 'draft',
            'rows' => json_encode($read->rows, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'layout' => $layout === null ? null : ['headerRow' => $layout->headerRow, 'columns' => $layout->columns],
            'created_by' => $by->id,
        ]);
    }

    /** The statement's layout: as saved, or detected. */
    public function layout(BankStatement $statement): ?StatementLayout
    {
        $saved = $statement->layout;

        if (is_array($saved) && isset($saved['headerRow'], $saved['columns']) && is_array($saved['columns'])) {
            return StatementLayout::fromInput((int) $saved['headerRow'], $saved['columns'], $statement->bank);
        }

        return StatementLayout::detect($statement->fileRows());
    }

    /**
     * What importing would do.
     *
     * @return array{lines: list<Previewed>, errors: list<Problem>, counts: array{rows: int, new: int, duplicates: int, errors: int, in: int, out: int}, from: string|null, to: string|null, closing: int|null, balanceBreak: int|null, order: string}
     */
    public function preview(BankStatement $statement, StatementLayout $layout): array
    {
        $parsed = StatementParser::parse($statement->fileRows(), $layout);
        $fingerprints = $this->fingerprints($statement->company_id, $statement->money_account_id, $parsed['lines']);
        $existing = BankLine::query()->withoutGlobalScope('company')->where('money_account_id', $statement->money_account_id)
            ->whereIn('fingerprint', $fingerprints)->pluck('fingerprint')->flip();

        $lines = [];
        $in = $out = $new = 0;

        foreach ($parsed['lines'] as $i => $line) {
            $duplicate = isset($existing[$fingerprints[$i]]);
            $lines[] = [...$line, 'duplicate' => $duplicate];

            if (! $duplicate) {
                $new++;
                $line['amount'] > 0 ? $in += $line['amount'] : $out -= $line['amount'];
            }
        }

        $dates = array_column($parsed['lines'], 'date');

        return [
            'lines' => $lines,
            'errors' => $parsed['errors'],
            'counts' => ['rows' => count($parsed['lines']) + count($parsed['errors']), 'new' => $new, 'duplicates' => count($lines) - $new, 'errors' => count($parsed['errors']), 'in' => $in, 'out' => $out],
            'from' => $dates === [] ? null : min($dates),
            'to' => $dates === [] ? null : max($dates),
            'closing' => self::closing($parsed['lines']),
            'balanceBreak' => self::balanceBreak($parsed['lines']),
            'order' => $parsed['order'],
        ];
    }

    public function import(BankStatement $statement, StatementLayout $layout, User $by): BankStatement
    {
        if ($statement->status !== 'draft') {
            throw ValidationException::withMessages(['statement' => 'This statement has already been imported.']);
        }

        if (($problems = $layout->problems()) !== []) {
            throw ValidationException::withMessages($problems);
        }

        $preview = $this->preview($statement, $layout);

        if ($preview['counts']['errors'] > 0) {
            throw ValidationException::withMessages(['statement' => 'Fix the rows that can’t be read (or the column mapping) before importing.']);
        }

        if ($preview['lines'] === []) {
            throw ValidationException::withMessages(['statement' => 'No transactions were found with these columns.']);
        }

        return DB::transaction(function () use ($statement, $layout, $preview, $by): BankStatement {
            $rules = BankRule::query()->withoutGlobalScope('company')->where('company_id', $statement->company_id)->where('active', true)
                ->orderBy('position')->orderBy('id')->get();
            $fingerprints = $this->fingerprints($statement->company_id, $statement->money_account_id, $preview['lines']);
            $added = 0;

            foreach ($preview['lines'] as $i => $line) {
                if ($line['duplicate']) {
                    continue;
                }

                $row = new BankLine([
                    'company_id' => $statement->company_id, 'money_account_id' => $statement->money_account_id, 'bank_statement_id' => $statement->id,
                    'date' => $line['date'], 'value_date' => $line['valueDate'], 'narration' => $line['narration'], 'reference' => $line['reference'],
                    'amount_paise' => $line['amount'], 'balance_paise' => $line['balance'], 'fingerprint' => $fingerprints[$i], 'status' => BankLine::UNMATCHED,
                ]);
                $rule = $rules->first(fn (BankRule $r) => $r->matches($row));

                if ($rule !== null) {
                    $row->bank_rule_id = $rule->id;

                    if ($rule->action === 'ignore') {
                        $row->fill(['status' => BankLine::IGNORED, 'matched_by' => $by->id, 'matched_at' => now()]);
                    }
                }

                $row->save();
                $added++;
            }

            $statement->update([
                'status' => 'imported', 'rows' => null, 'layout' => ['headerRow' => $layout->headerRow, 'columns' => $layout->columns],
                'period_from' => $preview['from'], 'period_to' => $preview['to'], 'closing_paise' => $preview['closing'],
                'lines_count' => $added, 'duplicates_count' => $preview['counts']['duplicates'], 'imported_at' => now(),
            ]);

            return $statement;
        });
    }

    /**
     * @param  list<Parsed>|list<Previewed>  $lines
     * @return list<string>
     */
    private function fingerprints(int $companyId, int $accountId, array $lines): array
    {
        $seen = [];
        $out = [];

        foreach ($lines as $line) {
            $narration = (string) preg_replace('/\s+/', ' ', mb_strtolower(trim($line['narration'])));
            $key = implode('|', [$accountId, $line['date'], $line['amount'], $line['balance'] ?? '', $narration]);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            $out[] = $this->crypto->blindIndex($companyId, $key.'|'.$seen[$key], 'bank_lines.fingerprint');
        }

        return $out;
    }

    /**
     * The balance the statement ends on: the last line's, in the file's own order (newest-first
     * files end on their first line).
     *
     * @param  list<Parsed>  $lines
     */
    private static function closing(array $lines): ?int
    {
        if ($lines === []) {
            return null;
        }

        $byRow = $lines;
        usort($byRow, fn (array $a, array $b) => $a['row'] <=> $b['row']);
        $newestFirst = $byRow[0]['date'] > $byRow[count($byRow) - 1]['date'];
        $last = $newestFirst ? $byRow[0] : $byRow[count($byRow) - 1];

        return $last['balance'];
    }

    /**
     * The first row where the running balance doesn't follow from the amounts, if the statement
     * has balances: a sign the withdrawal and deposit columns are swapped or mis-mapped.
     *
     * @param  list<Parsed>  $lines
     */
    private static function balanceBreak(array $lines): ?int
    {
        $byRow = $lines;
        usort($byRow, fn (array $a, array $b) => $a['row'] <=> $b['row']);

        if (count($byRow) < 2 || in_array(null, array_column($byRow, 'balance'), true)) {
            return null;
        }

        $newestFirst = $byRow[0]['date'] > $byRow[count($byRow) - 1]['date'];
        $ordered = $newestFirst ? array_reverse($byRow) : $byRow;

        for ($i = 1; $i < count($ordered); $i++) {
            if ((int) $ordered[$i - 1]['balance'] + $ordered[$i]['amount'] !== (int) $ordered[$i]['balance']) {
                return $ordered[$i]['row'];
            }
        }

        return null;
    }
}
