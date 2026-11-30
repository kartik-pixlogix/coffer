<?php

declare(strict_types=1);

namespace App\Services\Bank;

use App\Services\Timesheets\Import\ImportDates;
use App\Support\Money;

/**
 * Turns a statement's rows into transactions with a layout (D176). Money in is positive, out
 * negative, in paise. Amounts read "1,23,456.78", "1234.5", "(500.00)", "-500", "500.00 Cr" or
 * "500.00 Dr"; dates as the timesheet import reads them (day first unless the file shows
 * otherwise), with any time of day dropped. Rows without a date are preamble, footer or
 * subtotals ("Opening balance", "Total") and are skipped; a dated row whose money can't be
 * read is an error for the preview.
 *
 * @phpstan-type Parsed array{row: int, date: string, valueDate: string|null, narration: string, reference: string|null, amount: int, balance: int|null}
 * @phpstan-type Problem array{row: int, message: string}
 */
final class StatementParser
{
    /**
     * @param  list<list<string>>  $rows
     * @return array{lines: list<Parsed>, errors: list<Problem>, order: string}
     */
    public static function parse(array $rows, StatementLayout $layout): array
    {
        $c = $layout->columns;
        $cell = fn (array $row, ?int $i): string => $i === null ? '' : trim((string) ($row[$i] ?? ''));
        $body = array_slice($rows, $layout->headerRow + 1, null, true);
        $order = ImportDates::order(array_map(fn (array $row) => self::stripTime($cell($row, $c['date'])), $body));
        $lines = [];
        $errors = [];

        foreach ($body as $i => $row) {
            $rowNo = $i + 1;
            $rawDate = self::stripTime($cell($row, $c['date']));
            $date = $rawDate === '' ? null : ImportDates::parse($rawDate, $order);

            if ($date === null || $date['kind'] !== 'day') {
                // A footer or subtotal row: nothing to read. A row with money but no usable date is a problem.
                if ($rawDate !== '' && self::hasMoney($row, $c, $cell)) {
                    $errors[] = ['row' => $rowNo, 'message' => $date !== null && $date['kind'] === 'impossible' ? $date['message'] : "“{$rawDate}” isn’t a date."];
                }

                continue;
            }

            $amount = self::amountOf($row, $c, $cell);

            if ($amount === null) {
                $errors[] = ['row' => $rowNo, 'message' => 'The withdrawal or deposit can’t be read.'];

                continue;
            }

            if ($amount === 0) {
                continue;
            }

            $valueDate = $c['valueDate'] !== null && $c['valueDate'] !== $c['date'] ? ImportDates::parse(self::stripTime($cell($row, $c['valueDate'])), $order) : null;
            $balance = $c['balance'] === null ? null : self::money($cell($row, $c['balance']), signed: true);
            $narration = mb_substr($cell($row, $c['narration']), 0, 500);

            $lines[] = [
                'row' => $rowNo,
                'date' => $date['date']->toDateString(),
                'valueDate' => $valueDate !== null && $valueDate['kind'] === 'day' ? $valueDate['date']->toDateString() : null,
                'narration' => $narration === '' ? '—' : $narration,
                'reference' => self::reference($cell($row, $c['reference'])),
                'amount' => $amount,
                'balance' => $balance,
            ];
        }

        // Some banks list newest first: keep the statement's own order for the balance check, but date order for the books.
        usort($lines, fn (array $a, array $b) => $a['date'] <=> $b['date'] ?: $a['row'] <=> $b['row']);

        return ['lines' => $lines, 'errors' => $errors, 'order' => $order];
    }

    /**
     * Money in a cell, in paise: positive unless marked negative ("-", brackets, or "Dr" when
     * `$signed`). Null when the cell isn't money at all; 0 for an empty cell.
     */
    public static function money(string $raw, bool $signed = false): ?int
    {
        $text = strtoupper(trim(str_replace(['₹', 'INR', 'RS.', 'RS'], '', strtoupper($raw))));

        if ($text === '' || $text === '-' || $text === '—') {
            return 0;
        }

        $negative = false;

        if (preg_match('/^\((.*)\)$/', $text, $m) === 1) {
            $negative = true;
            $text = trim($m[1]);
        }

        if (preg_match('/^(.*?)\s*(CR|DR)\.?$/', $text, $m) === 1) {
            $negative = $negative || ($signed && $m[2] === 'DR');
            $text = trim($m[1]);
        }

        if (str_starts_with($text, '-')) {
            $negative = true;
            $text = ltrim(substr($text, 1));
        }

        $paise = Money::parseRupees($text);

        return $paise === null ? null : ($negative ? -$paise : $paise);
    }

    /**
     * @param  list<string>  $row
     * @param  array<string, int|null>  $c
     * @param  \Closure(array<int, string>, int|null): string  $cell
     */
    private static function amountOf(array $row, array $c, \Closure $cell): ?int
    {
        if ($c['debit'] !== null && $c['credit'] !== null) {
            $out = self::money($cell($row, $c['debit']));
            $in = self::money($cell($row, $c['credit']));

            return $out === null || $in === null ? null : abs($in) - abs($out);
        }

        $amount = self::money($cell($row, $c['amount']), signed: true);

        if ($amount === null) {
            return null;
        }

        // A separate Dr/Cr column says which way it went.
        $type = strtoupper($cell($row, $c['drcr']));

        return match (true) {
            str_starts_with($type, 'D'), str_contains($type, 'WITHDRAW') => -abs($amount),
            str_starts_with($type, 'C'), str_contains($type, 'DEPOSIT') => abs($amount),
            default => $amount,
        };
    }

    /**
     * @param  list<string>  $row
     * @param  array<string, int|null>  $c
     * @param  \Closure(array<int, string>, int|null): string  $cell
     */
    private static function hasMoney(array $row, array $c, \Closure $cell): bool
    {
        foreach (['debit', 'credit', 'amount'] as $field) {
            $value = self::money($cell($row, $c[$field]));

            if ($value !== null && $value !== 0) {
                return true;
            }
        }

        return false;
    }

    private static function reference(string $raw): ?string
    {
        $value = trim($raw);

        return $value === '' || preg_match('/^0+$/', $value) === 1 ? null : mb_substr($value, 0, 64);
    }

    /** "01/11/2026 10:23:45" → "01/11/2026". */
    private static function stripTime(string $raw): string
    {
        return trim((string) preg_replace('/[\sT]+\d{1,2}:\d{2}(:\d{2})?(\s?[AP]M)?$/i', '', $raw));
    }
}
