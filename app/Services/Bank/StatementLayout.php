<?php

declare(strict_types=1);

namespace App\Services\Bank;

/**
 * Where things are in a statement (D176): the header row and which column holds the date,
 * narration, reference, withdrawals and deposits (or one amount with a Dr/Cr column) and the
 * balance. Detected from the column names HDFC, ICICI, Axis, Kotak, SBI and most other Indian
 * banks use, after any preamble (account number, address, period); the mapping step can
 * change any of it. [VERIFY] against each bank's real statements once samples are in.
 *
 * @phpstan-type Columns array{date: int|null, valueDate: int|null, narration: int|null, reference: int|null, debit: int|null, credit: int|null, amount: int|null, drcr: int|null, balance: int|null}
 */
final class StatementLayout
{
    public const array FIELDS = ['date', 'valueDate', 'narration', 'reference', 'debit', 'credit', 'amount', 'drcr', 'balance'];

    /** Column names, lower-cased with everything but letters and digits removed. */
    private const array ALIASES = [
        'date' => ['date', 'txndate', 'transactiondate', 'trandate', 'trndate', 'postingdate', 'postdate', 'transactiondt', 'txndt'],
        'valueDate' => ['valuedate', 'valuedt', 'valdate'],
        'narration' => ['narration', 'description', 'particulars', 'transactionremarks', 'remarks', 'details', 'transactiondetails', 'transactiondescription', 'narrative'],
        'reference' => ['chqrefno', 'chqrefnumber', 'refnochequeno', 'chequenumber', 'chqno', 'chequeno', 'referenceno', 'refno', 'utr', 'utrno', 'chequerefno', 'refchqno', 'chequereferenceno'],
        'debit' => ['withdrawalamt', 'withdrawalamount', 'withdrawalamountinr', 'withdrawal', 'withdrawals', 'debit', 'debitamount', 'debitamountinr', 'dr', 'debits', 'withdrawalsdr', 'debitinr'],
        'credit' => ['depositamt', 'depositamount', 'depositamountinr', 'deposit', 'deposits', 'credit', 'creditamount', 'creditamountinr', 'cr', 'credits', 'depositscr', 'creditinr'],
        'amount' => ['amount', 'transactionamount', 'amountinr', 'txnamount', 'amt'],
        'drcr' => ['drcr', 'crdr', 'type', 'debitcredit', 'transactiontype', 'txntype', 'drcrindicator'],
        'balance' => ['closingbalance', 'balance', 'balanceinr', 'bal', 'runningbalance', 'availablebalance', 'closingbal', 'balanceamount'],
    ];

    /** @param Columns $columns */
    public function __construct(
        public readonly int $headerRow,
        public readonly array $columns,
        public readonly string $bank,
    ) {}

    /**
     * The first row (within the first 40) that names a date, a narration and money columns.
     *
     * @param  list<list<string>>  $rows
     */
    public static function detect(array $rows): ?self
    {
        foreach (array_slice($rows, 0, 40, true) as $i => $row) {
            $columns = self::match($row);

            if ($columns['date'] !== null && $columns['narration'] !== null && (($columns['debit'] !== null && $columns['credit'] !== null) || $columns['amount'] !== null)) {
                return new self($i, $columns, self::bank($row));
            }
        }

        return null;
    }

    /**
     * A layout from the mapping step's choices (column numbers, or null).
     *
     * @param  array<string, mixed>  $input
     */
    public static function fromInput(int $headerRow, array $input, string $bank = 'Other'): self
    {
        $column = function (string $field) use ($input): ?int {
            $value = $input[$field] ?? null;

            return is_numeric($value) && (int) $value >= 0 ? (int) $value : null;
        };

        return new self($headerRow, [
            'date' => $column('date'), 'valueDate' => $column('valueDate'), 'narration' => $column('narration'), 'reference' => $column('reference'),
            'debit' => $column('debit'), 'credit' => $column('credit'), 'amount' => $column('amount'), 'drcr' => $column('drcr'), 'balance' => $column('balance'),
        ], $bank);
    }

    /** @return array<string, string> what is missing for the layout to be usable, by field */
    public function problems(): array
    {
        $out = [];

        if ($this->columns['date'] === null) {
            $out['date'] = 'Pick the column with the transaction date.';
        }

        if ($this->columns['narration'] === null) {
            $out['narration'] = 'Pick the column with the narration or description.';
        }

        if ($this->columns['amount'] === null && ($this->columns['debit'] === null || $this->columns['credit'] === null)) {
            $out['debit'] = 'Pick the withdrawal and deposit columns, or one amount column.';
        }

        return $out;
    }

    /**
     * @param  list<string>  $row
     * @return Columns
     */
    private static function match(array $row): array
    {
        $columns = array_fill_keys(self::FIELDS, null);

        foreach ($row as $index => $cell) {
            $key = self::key($cell);

            foreach (self::ALIASES as $field => $names) {
                if ($columns[$field] === null && in_array($key, $names, true)) {
                    $columns[$field] = $index;

                    break;
                }
            }
        }

        // Some banks only have a value date: use it as the date.
        if ($columns['date'] === null && $columns['valueDate'] !== null) {
            $columns['date'] = $columns['valueDate'];
        }

        /** @var Columns $columns */
        return $columns;
    }

    /** @param list<string> $row */
    private static function bank(array $row): string
    {
        $keys = array_map(self::key(...), $row);
        $has = fn (string ...$names) => array_intersect($names, $keys) !== [];

        return match (true) {
            $has('transactionremarks') => 'ICICI Bank',
            $has('narration') && $has('closingbalance') => 'HDFC Bank',
            $has('particulars') && $has('bal', 'sol') => 'Axis Bank',
            $has('txndate') => 'State Bank of India',
            $has('description') && $has('chqrefno') => 'Kotak Mahindra Bank',
            default => 'Other',
        };
    }

    public static function key(string $cell): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($cell));
    }
}
