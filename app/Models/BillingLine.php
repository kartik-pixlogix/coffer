<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One line of an invoice, quote, credit note or recurring invoice (D166): what was supplied,
 * its HSN/SAC, quantity (in thousandths) and unit price, the GST rate and the tax on it,
 * worked out per line the way the invoice prints it.
 *
 * @property int $id
 * @property int $company_id
 * @property string $lineable_type
 * @property int $lineable_id
 * @property int $position
 * @property int|null $source_line_id the invoice line a credit note line credits
 * @property string $description
 * @property string|null $hsn_sac
 * @property string|null $unit
 * @property int $quantity_milli
 * @property int $unit_paise
 * @property int|null $foreign_unit_minor the price in the document's currency (D173)
 * @property int $rate_bps
 * @property int $taxable_paise
 * @property int|null $foreign_taxable_minor
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 */
#[Fillable([
    'company_id', 'lineable_type', 'lineable_id', 'position', 'source_line_id', 'description', 'hsn_sac', 'unit', 'quantity_milli', 'unit_paise',
    'rate_bps', 'taxable_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'foreign_unit_minor', 'foreign_taxable_minor',
])]
class BillingLine extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity_milli' => 'integer',
            'unit_paise' => 'integer',
            'rate_bps' => 'integer',
            'taxable_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'foreign_unit_minor' => 'integer',
            'foreign_taxable_minor' => 'integer',
        ];
    }

    /** @return MorphTo<Model, $this> */
    public function lineable(): MorphTo
    {
        return $this->morphTo();
    }

    public function gstPaise(): int
    {
        return $this->cgst_paise + $this->sgst_paise + $this->igst_paise;
    }

    /** "2", "1.5": the quantity as typed. */
    public function quantity(): string
    {
        return rtrim(rtrim(number_format($this->quantity_milli / 1000, 3, '.', ''), '0'), '.');
    }
}
