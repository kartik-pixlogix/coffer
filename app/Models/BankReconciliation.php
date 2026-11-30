<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A money account reconciled to a date (D179): the books agreed with the bank's balance then,
 * and the account is locked up to that date, so nothing on it can be posted, changed or
 * reversed on or before it until the reconciliation is undone.
 *
 * @property int $id
 * @property int $company_id
 * @property int $money_account_id
 * @property CarbonImmutable $reconciled_to
 * @property int $statement_paise
 * @property int $book_paise
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property-read MoneyAccount $moneyAccount
 */
#[Fillable(['company_id', 'money_account_id', 'reconciled_to', 'statement_paise', 'book_paise', 'created_by'])]
class BankReconciliation extends Model
{
    use Audited;
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['reconciled_to' => 'immutable_date', 'statement_paise' => 'integer', 'book_paise' => 'integer'];
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    public function auditLabel(): string
    {
        return 'Reconciliation to '.$this->reconciled_to->toDateString();
    }
}
