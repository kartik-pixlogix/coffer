<?php

declare(strict_types=1);

namespace App\Services\Bank;

use DateTimeInterface;
use RuntimeException;
use Spatie\SimpleExcel\SimpleExcelReader;
use SplFileObject;
use Throwable;

/**
 * A bank statement as rows of text (D176): CSV (`,` `;` or tab) or XLSX, exactly as the bank
 * exported it, preamble and footer included; StatementLayout finds the header row. Excel
 * dates arrive as Y-m-d. At most 6,000 rows; PDF statements aren't read (export CSV or Excel
 * from net banking instead).
 */
final class StatementFile
{
    public const int MAX_ROWS = 6000;

    public const int MAX_KB = 5120;

    /** @param list<list<string>> $rows */
    private function __construct(public readonly array $rows) {}

    /** @throws RuntimeException with a message for the person when the file can't be used */
    public static function read(string $path, string $name): self
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        $rows = match ($extension) {
            'csv', 'txt' => self::csv($path),
            'xlsx' => self::xlsx($path),
            'xls' => throw new RuntimeException('Save the statement as .xlsx or .csv first: old .xls files can’t be read.'),
            'pdf' => throw new RuntimeException('PDF statements can’t be read. Download the statement as CSV or Excel from net banking.'),
            default => throw new RuntimeException('Upload the statement as a .csv or .xlsx file.'),
        };

        $rows = array_values(array_filter($rows, fn (array $row) => implode('', $row) !== ''));

        if ($rows === []) {
            throw new RuntimeException('This file is empty.');
        }

        return new self($rows);
    }

    /** @return list<list<string>> */
    private static function csv(string $path): array
    {
        $file = new SplFileObject($path, 'r');
        $sample = '';

        for ($i = 0; $i < 40 && ! $file->eof(); $i++) {
            $sample .= (string) $file->fgets();
        }

        $file->rewind();
        $counts = [',' => substr_count($sample, ','), ';' => substr_count($sample, ';'), "\t" => substr_count($sample, "\t")];
        arsort($counts);
        $delimiter = $counts[(string) array_key_first($counts)] > 0 ? (string) array_key_first($counts) : ',';

        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);
        $file->setCsvControl($delimiter, '"', '');
        $rows = [];

        foreach ($file as $line) {
            if (! is_array($line) || $line === [null]) {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                throw new RuntimeException('This statement has more than 6,000 rows. Split it into smaller periods.');
            }

            $cells = array_map(fn ($cell) => self::clean((string) $cell), array_values($line));

            if ($rows === [] && isset($cells[0])) {
                $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', $cells[0]) ?? $cells[0];
            }

            $rows[] = $cells;
        }

        return $rows;
    }

    /** @return list<list<string>> */
    private static function xlsx(string $path): array
    {
        try {
            $reader = SimpleExcelReader::create($path, 'xlsx')->noHeaderRow();
            $rows = [];

            foreach ($reader->getRows() as $row) {
                if (count($rows) >= self::MAX_ROWS) {
                    throw new RuntimeException('This statement has more than 6,000 rows. Split it into smaller periods.');
                }

                $rows[] = array_values(array_map(fn ($cell) => match (true) {
                    $cell instanceof DateTimeInterface => $cell->format('Y-m-d'),
                    is_float($cell) => rtrim(rtrim(number_format($cell, 2, '.', ''), '0'), '.'),
                    is_scalar($cell) => self::clean((string) $cell),
                    default => '',
                }, $row));
            }

            return $rows;
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            throw new RuntimeException('This Excel file couldn’t be read. Save it again as .xlsx or .csv.');
        }
    }

    private static function clean(string $cell): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $cell)));
    }
}
