<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasVoucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Open foreign-currency balances restated at the closing rate on a year's last day (D175),
 * reversed on the next day, so receipts are still settled at what invoices were booked at.
 *
 * @property int $id
 * @property int $company_id
 * @property CarbonImmutable $revalued_on
 * @property CarbonImmutable $reversed_on
 * @property int $net_paise gain (+) or loss (−)
 * @property int|null $journal_entry_id
 * @property int|null $reversal_entry_id
 * @property int|null $created_by
 * @property-read Collection<int, FxRevaluationLine> $lines
 */
#[Fillable(['company_id', 'revalued_on', 'reversed_on', 'net_paise', 'journal_entry_id', 'reversal_entry_id', 'created_by'])]
class FxRevaluation extends Model
{
    use Audited;
    use BelongsToCompany;
    use HasVoucher;

    protected function casts(): array
    {
        return ['revalued_on' => 'immutable_date', 'reversed_on' => 'immutable_date', 'net_paise' => 'integer'];
    }

    /** @return HasMany<FxRevaluationLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(FxRevaluationLine::class)->orderBy('id');
    }

    public function auditLabel(): string
    {
        return 'Exchange revaluation of '.$this->revalued_on->toDateString();
    }
}
