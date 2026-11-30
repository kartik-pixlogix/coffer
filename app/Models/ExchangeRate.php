<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A rate used on a date (D171): rupees per unit in millionths. Saved whenever an invoice,
 * receipt or conversion uses one, or fetched from the ECB, so the next form can suggest it.
 *
 * @property int $id
 * @property int $company_id
 * @property Currency $currency
 * @property CarbonImmutable $date
 * @property int $rate_micro
 * @property string $source manual | ecb
 */
#[Fillable(['company_id', 'currency', 'date', 'rate_micro', 'source'])]
class ExchangeRate extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['currency' => Currency::class, 'date' => 'immutable_date', 'rate_micro' => 'integer'];
    }
}
