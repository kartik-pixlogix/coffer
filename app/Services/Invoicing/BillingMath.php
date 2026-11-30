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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The arithmetic of an invoice, quote or credit note (D166). Each line's taxable value is
 * quantity × unit price, rounded to the paisa; its tax is worked out per line at its rate
 * the way the invoice prints it (CGST and SGST each at half the rate, rounded separately).
 * Only a regular-registered company charges GST; an export is zero-rated (the rate is kept
 * for GSTR-1, the tax is nil). [VERIFY] per-line rounding with the CA.
 *
 * @phpstan-type Line array{position: int, source_line_id: int|null, description: string, hsn_sac: string|null, unit: string|null, quantity_milli: int, unit_paise: int, rate_bps: int, taxable_paise: int, cgst_paise: int, sgst_paise: int, igst_paise: int}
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
     * Validates and prices the lines typed on a form. Errors are keyed `lines.{i}.{field}`.
     *
     * @param  array<int, mixed>  $input
     * @return list<Line>
     */
    public static function lines(Company $company, GstSupply $supply, array $input): array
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
            $rate = is_numeric($row['rate_bps'] ?? null) ? (int) $row['rate_bps'] : 0;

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

            if (! GstRates::exists($rate)) {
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
                'rate_bps' => $charges ? $rate : 0,
            ], $supply);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }

    /**
     * A line's taxable value and tax.
     *
     * @param  array{position: int, source_line_id: int|null, description: string, hsn_sac: string|null, unit: string|null, quantity_milli: int, unit_paise: int, rate_bps: int}  $line
     * @return Line
     */
    public static function price(array $line, GstSupply $supply, ?int $taxable = null): array
    {
        $taxable ??= intdiv($line['quantity_milli'] * $line['unit_paise'] + 500, 1000);
        $tax = GstCalculator::tax($taxable, $line['rate_bps'], $supply);

        return [...$line, 'taxable_paise' => $taxable, 'cgst_paise' => $tax['cgst'], 'sgst_paise' => $tax['sgst'], 'igst_paise' => $tax['igst']];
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
     * @return list<array{position: int, source_line_id: int|null, description: string, hsn_sac: string|null, unit: string|null, quantity_milli: int, unit_paise: int, rate_bps: int}>
     */
    public static function copy(Model $document): array
    {
        return array_values(BillingLine::query()->withoutGlobalScopes()
            ->where('lineable_type', $document->getMorphClass())->where('lineable_id', $document->getKey())
            ->orderBy('position')->orderBy('id')->get()
            ->map(fn (BillingLine $l) => [
                'position' => $l->position, 'source_line_id' => null, 'description' => $l->description, 'hsn_sac' => $l->hsn_sac, 'unit' => $l->unit,
                'quantity_milli' => $l->quantity_milli, 'unit_paise' => $l->unit_paise, 'rate_bps' => $l->rate_bps,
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
