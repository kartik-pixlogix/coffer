<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\ClientKind;
use App\Enums\GstSupply;
use App\Models\BillingLine;
use App\Models\Client;
use App\Models\Company;
use App\Services\Tax\GstCalculator;
use App\Services\Tax\GstRates;
use App\Support\Fx;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The arithmetic of an invoice, quote or credit note (D166). Each line's taxable value is
 * quantity × unit price, rounded to the paisa; its tax is worked out per line at its rate
 * the way the invoice prints it (CGST and SGST each at half the rate, rounded separately).
 * Only a regular-registered company charges GST; an export is zero-rated (the rate is kept
 * for GSTR-1, the tax is nil) unless it goes with IGST (D174). [VERIFY] per-line rounding with the CA.
 *
 * A foreign-currency document (D173) has its prices in that currency (`foreign_unit_minor`):
 * each line's foreign value is quantity × price to the cent, and its rupee value (what GSTR-1
 * and the books read) is that at the document's rate.
 *
 * @phpstan-type Line array{position: int, source_line_id: int|null, description: string, hsn_sac: string|null, unit: string|null, quantity_milli: int, unit_paise: int, foreign_unit_minor: int|null, rate_bps: int, taxable_paise: int, foreign_taxable_minor: int|null, cgst_paise: int, sgst_paise: int, igst_paise: int}
 * @phpstan-type Draft array{position: int, source_line_id: int|null, description: string, hsn_sac: string|null, unit: string|null, quantity_milli: int, unit_paise: int, foreign_unit_minor?: int|null, rate_bps: int}
 * @phpstan-type Totals array{subtotal_paise: int, cgst_paise: int, sgst_paise: int, igst_paise: int, total_paise: int}
 */
final class BillingMath
{
    public const int MAX_LINES = 100;

    /** Where a supply to this client happens: from its GSTIN or state, or abroad. */
    public static function supply(Company $company, Client $client): GstSupply
    {
        return GstCalculator::supply($company->state_code, self::placeOfSupply($company, $client), $client->kind === ClientKind::Foreign, inward: false);
    }

    /** The place of supply's state code (the client's), or null for an export. */
    public static function placeOfSupply(Company $company, Client $client): ?string
    {
        return match ($client->kind) {
            ClientKind::Foreign => null,
            ClientKind::Registered => $client->gstin !== null ? substr($client->gstin, 0, 2) : $client->state_code,
            ClientKind::Unregistered => $client->state_code ?? $company->state_code,
        };
    }

    /**
     * Validates and prices the lines typed on a form. Errors are keyed `lines.{i}.{field}`. With
     * a rate, each `unit_paise` typed is the price in the document's currency (D173).
     *
     * @param  array<int, mixed>  $input
     * @return list<Line>
     */
    public static function lines(Company $company, GstSupply $supply, array $input, ?int $rate = null, bool $exportIgst = false): array
    {
        $charges = $company->gst_registration->isRegular();
        $errors = [];
        $lines = [];

        if ($input === []) {
            throw ValidationException::withMessages(['lines' => 'Add at least one line.']);
        }

        if (count($input) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'An invoice can have up to '.self::MAX_LINES.' lines.']);
        }

        foreach (array_values($input) as $i => $raw) {
            $row = is_array($raw) ? $raw : [];
            $description = is_string($row['description'] ?? null) ? trim($row['description']) : '';
            $hsn = is_string($row['hsn_sac'] ?? null) ? (string) preg_replace('/\D/', '', $row['hsn_sac']) : '';
            $unit = is_string($row['unit'] ?? null) ? strtoupper(trim($row['unit'])) : '';
            $quantity = self::milli($row['quantity'] ?? null);
            $price = is_numeric($row['unit_paise'] ?? null) ? (int) $row['unit_paise'] : -1;
            $gst = is_numeric($row['rate_bps'] ?? null) ? (int) $row['rate_bps'] : 0;

            if ($description === '' || mb_strlen($description) > 255) {
                $errors["lines.{$i}.description"] = 'Describe what was supplied (up to 255 characters).';
            }

            if ($hsn !== '' && (strlen($hsn) < 4 || strlen($hsn) > 8)) {
                $errors["lines.{$i}.hsn_sac"] = 'An HSN or SAC code is 4 to 8 digits.';
            }

            if (mb_strlen($unit) > 8) {
                $errors["lines.{$i}.unit"] = 'Keep the unit short, like HRS or NOS.';
            }

            if ($quantity === null || $quantity <= 0 || $quantity > 1_000_000_000) {
                $errors["lines.{$i}.quantity"] = 'Enter a quantity more than 0, up to 3 decimals.';
            }

            if ($price < 0 || $price > 10_000_000_000_000) {
                $errors["lines.{$i}.unit_paise"] = 'Enter the price per unit.';
            }

            if (! GstRates::exists($gst)) {
                $errors["lines.{$i}.rate_bps"] = 'Pick a GST rate.';
            }

            if (isset($errors["lines.{$i}.quantity"]) || isset($errors["lines.{$i}.unit_paise"])) {
                continue;
            }

            $lines[] = self::price([
                'position' => $i,
                'source_line_id' => null,
                'description' => $description,
                'hsn_sac' => $hsn === '' ? null : $hsn,
                'unit' => $unit === '' ? null : $unit,
                'quantity_milli' => (int) $quantity,
                'unit_paise' => $price,
                'foreign_unit_minor' => $rate === null ? null : $price,
                'rate_bps' => $charges ? $gst : 0,
            ], $supply, null, $rate, $exportIgst);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }

    /**
     * A line's taxable value and tax. `$taxable` overrides the value (a credit note), in the
     * document's currency; a foreign-currency line needs the document's `$rate` (D173). An
     * export with IGST (D174) is taxed as an inter-state supply.
     *
     * @param  Draft  $line
     * @return Line
     */
    public static function price(array $line, GstSupply $supply, ?int $taxable = null, ?int $rate = null, bool $exportIgst = false): array
    {
        $foreignUnit = $line['foreign_unit_minor'] ?? null;
        $foreignTaxable = null;

        if ($foreignUnit !== null && $rate !== null) {
            $foreignTaxable = $taxable ?? intdiv($line['quantity_milli'] * $foreignUnit + 500, 1000);
            $taxable = Fx::toPaise($foreignTaxable, $rate);
            $line['unit_paise'] = Fx::toPaise($foreignUnit, $rate);
        } else {
            $foreignUnit = null;
            $taxable ??= intdiv($line['quantity_milli'] * $line['unit_paise'] + 500, 1000);
        }

        $tax = GstCalculator::tax($taxable, $line['rate_bps'], $supply === GstSupply::Export && $exportIgst ? GstSupply::Inter : $supply);

        return [
            'position' => $line['position'], 'source_line_id' => $line['source_line_id'], 'description' => $line['description'], 'hsn_sac' => $line['hsn_sac'],
            'unit' => $line['unit'], 'quantity_milli' => $line['quantity_milli'], 'unit_paise' => $line['unit_paise'], 'foreign_unit_minor' => $foreignUnit,
            'rate_bps' => $line['rate_bps'], 'taxable_paise' => $taxable, 'foreign_taxable_minor' => $foreignTaxable,
            'cgst_paise' => $tax['cgst'], 'sgst_paise' => $tax['sgst'], 'igst_paise' => $tax['igst'],
        ];
    }

    /**
     * What a foreign-currency document bills, in its currency; null for a rupee one.
     *
     * @param  list<Line>  $lines
     */
    public static function foreignTotal(array $lines): ?int
    {
        $values = array_filter(array_column($lines, 'foreign_taxable_minor'), fn ($v) => $v !== null);

        return $values === [] ? null : (int) array_sum($values);
    }

    /**
     * @param  list<Line>  $lines
     * @return Totals
     */
    public static function totals(array $lines): array
    {
        $subtotal = $cgst = $sgst = $igst = 0;

        foreach ($lines as $line) {
            $subtotal += $line['taxable_paise'];
            $cgst += $line['cgst_paise'];
            $sgst += $line['sgst_paise'];
            $igst += $line['igst_paise'];
        }

        return ['subtotal_paise' => $subtotal, 'cgst_paise' => $cgst, 'sgst_paise' => $sgst, 'igst_paise' => $igst, 'total_paise' => $subtotal + $cgst + $sgst + $igst];
    }

    /**
     * Replaces a document's lines.
     *
     * @param  list<Line>  $lines
     */
    public static function save(Model $document, int $companyId, array $lines): void
    {
        BillingLine::query()->withoutGlobalScopes()
            ->where('lineable_type', $document->getMorphClass())->where('lineable_id', $document->getKey())->delete();

        foreach ($lines as $line) {
            BillingLine::query()->create([...$line, 'company_id' => $companyId, 'lineable_type' => $document->getMorphClass(), 'lineable_id' => $document->getKey()]);
        }
    }

    /**
     * A document's lines as arrays, to copy onto another (quote → invoice, recurring → invoice).
     *
     * @return list<Draft>
     */
    public static function copy(Model $document): array
    {
        return array_values(BillingLine::query()->withoutGlobalScopes()
            ->where('lineable_type', $document->getMorphClass())->where('lineable_id', $document->getKey())
            ->orderBy('position')->orderBy('id')->get()
            ->map(fn (BillingLine $l) => [
                'position' => $l->position, 'source_line_id' => null, 'description' => $l->description, 'hsn_sac' => $l->hsn_sac, 'unit' => $l->unit,
                'quantity_milli' => $l->quantity_milli, 'unit_paise' => $l->unit_paise, 'foreign_unit_minor' => $l->foreign_unit_minor, 'rate_bps' => $l->rate_bps,
            ])->all());
    }

    /** "1.5" → 1500; up to three decimals. */
    public static function milli(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value * 1000;
        }

        if (! is_string($value) && ! is_float($value)) {
            return null;
        }

        $text = trim((string) $value);

        if (preg_match('/^(\d{1,9})(?:\.(\d{1,3}))?$/', $text, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * 1000 + (int) str_pad($m[2] ?? '', 3, '0');
    }
}
