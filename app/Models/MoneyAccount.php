<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\MoneyAccountKind;
use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\EncryptsFields;
use App\Models\Concerns\FlushesReportCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where cash sits (spec §1): the company account (JV-level in a joint venture), one
 * account per JV side, and any extra bank or cash accounts.
 *
 * @property int $id
 * @property int|null $side_id
 * @property string $name
 * @property MoneyAccountKind $kind
 * @property Currency $currency INR, or the foreign currency an EEFC account holds (D172)
 * @property string|null $bank_label
 * @property int $position
 * @property CarbonImmutable|null $archived_at
 * @property-read Side|null $side
 */
#[Fillable(['company_id', 'side_id', 'name', 'kind', 'currency', 'bank_label', 'position', 'archived_at'])]
class MoneyAccount extends Model
{
    use Audited;
    use BelongsToCompany;
    use EncryptsFields;
    use FlushesReportCache;

    protected function casts(): array
    {
        return [
            'kind' => MoneyAccountKind::class,
            'currency' => Currency::class,
            'archived_at' => 'datetime',
        ];
    }

    protected $attributes = ['currency' => 'INR'];

    /** @return BelongsTo<Side, $this> */
    public function side(): BelongsTo
    {
        return $this->belongsTo(Side::class);
    }
}
