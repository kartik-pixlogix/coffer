<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\EncryptsFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An uploaded bank statement (D176). While a draft it keeps the file's rows (sealed) and the
 * column layout chosen; importing it adds its new lines and forgets the rows.
 *
 * @property int $id
 * @property int $company_id
 * @property int $money_account_id
 * @property string $file_name
 * @property string $bank
 * @property string $status draft | imported
 * @property string|null $rows JSON of the file's rows, sealed
 * @property array<string, mixed>|null $layout
 * @property CarbonImmutable|null $period_from
 * @property CarbonImmutable|null $period_to
 * @property int|null $closing_paise the last balance the statement shows
 * @property int $lines_count
 * @property int $duplicates_count
 * @property int|null $created_by
 * @property CarbonImmutable|null $imported_at
 * @property-read MoneyAccount $moneyAccount
 */
#[Fillable(['company_id', 'money_account_id', 'file_name', 'bank', 'status', 'rows', 'layout', 'period_from', 'period_to', 'closing_paise', 'lines_count', 'duplicates_count', 'created_by', 'imported_at'])]
class BankStatement extends Model
{
    use BelongsToCompany;
    use EncryptsFields;

    protected function casts(): array
    {
        return [
            'layout' => 'array',
            'period_from' => 'immutable_date',
            'period_to' => 'immutable_date',
            'closing_paise' => 'integer',
            'lines_count' => 'integer',
            'duplicates_count' => 'integer',
            'imported_at' => 'immutable_datetime',
        ];
    }

    /** @return list<list<string>> */
    public function fileRows(): array
    {
        $rows = json_decode((string) $this->rows, true);

        return is_array($rows) ? array_values(array_map(fn ($row) => array_values(array_map('strval', (array) $row)), $rows)) : [];
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /** @return HasMany<BankLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BankLine::class);
    }
}
