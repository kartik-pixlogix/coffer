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
 * A refund of IGST paid on exports (D174): Dr money, Cr IGST refund due.
 *
 * @property int $id
 * @property int $company_id
 * @property CarbonImmutable $received_on
 * @property int $amount_paise
 * @property int $money_account_id
 * @property string|null $reference
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property-read MoneyAccount $moneyAccount
 */
#[Fillable(['company_id', 'received_on', 'amount_paise', 'money_account_id', 'reference', 'journal_entry_id', 'created_by'])]
class GstRefund extends Model
{
    use Audited;
    use BelongsToCompany;
    use HasVoucher;

    protected function casts(): array
    {
        return ['received_on' => 'immutable_date', 'amount_paise' => 'integer'];
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    public function auditLabel(): string
    {
        return 'GST refund of '.$this->received_on->toDateString();
    }
}
