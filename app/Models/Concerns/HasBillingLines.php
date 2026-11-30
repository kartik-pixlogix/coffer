<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Enums\GstSupply;
use App\Models\BillingLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * An invoice, quote, credit note or recurring invoice: lines (D166) and totals kept in
 * `subtotal_paise`, `cgst_paise`, `sgst_paise`, `igst_paise` and `total_paise`.
 *
 * @mixin Model
 */
trait HasBillingLines
{
    /** @return MorphMany<BillingLine, $this> */
    public function lines(): MorphMany
    {
        return $this->morphMany(BillingLine::class, 'lineable')->orderBy('position')->orderBy('id');
    }

    /** @return array{cgst: int, sgst: int, igst: int} */
    public function heads(): array
    {
        return [
            'cgst' => (int) $this->getAttribute('cgst_paise'),
            'sgst' => (int) $this->getAttribute('sgst_paise'),
            'igst' => (int) $this->getAttribute('igst_paise'),
        ];
    }

    public function gstPaise(): int
    {
        return array_sum($this->heads());
    }

    public function supplyKind(): GstSupply
    {
        return GstSupply::from((string) $this->getAttribute('supply'));
    }
}
