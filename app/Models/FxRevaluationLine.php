<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One open invoice or foreign-currency account in a revaluation (D175).
 *
 * @property int $id
 * @property int $fx_revaluation_id
 * @property int|null $invoice_id
 * @property int|null $money_account_id
 * @property Currency $currency
 * @property int $foreign_minor
 * @property int $rate_micro
 * @property int $carrying_paise
 * @property int $adjustment_paise
 */
#[Fillable(['company_id', 'fx_revaluation_id', 'invoice_id', 'money_account_id', 'currency', 'foreign_minor', 'rate_micro', 'carrying_paise', 'adjustment_paise'])]
class FxRevaluationLine extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['currency' => Currency::class, 'foreign_minor' => 'integer', 'rate_micro' => 'integer', 'carrying_paise' => 'integer', 'adjustment_paise' => 'integer'];
    }
}
