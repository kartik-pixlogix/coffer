<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasVoucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Foreign currency sold for rupees (D172): out of a foreign-currency account at what it was
 * carried at, into a rupee account at what the bank paid; the difference is exchange gain or loss.
 *
 * @property int $id
 * @property int $company_id
 * @property CarbonImmutable $converted_on
 * @property int $from_account_id
 * @property int $to_account_id
 * @property int $foreign_minor
 * @property int $amount_paise
 * @property int $carrying_paise
 * @property int $fx_paise
 * @property string|null $reference
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property-read MoneyAccount $fromAccount
 * @property-read MoneyAccount $toAccount
 */
#[Fillable(['company_id', 'converted_on', 'from_account_id', 'to_account_id', 'foreign_minor', 'amount_paise', 'carrying_paise', 'fx_paise', 'reference', 'journal_entry_id', 'created_by'])]
class FxConversion extends Model
{
    use Audited;
    use BelongsToCompany;
    use HasVoucher;

    protected function casts(): array
    {
        return ['converted_on' => 'immutable_date', 'foreign_minor' => 'integer', 'amount_paise' => 'integer', 'carrying_paise' => 'integer', 'fx_paise' => 'integer'];
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'from_account_id');
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'to_account_id');
    }

    public function auditLabel(): string
    {
        return 'Currency conversion of '.$this->converted_on->toDateString();
    }
}
