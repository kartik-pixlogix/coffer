<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\EncryptsFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One transaction on a bank statement (D176, D177): money in positive, out negative. It is
 * unmatched until it is matched to an entry already in the books, or turned into one (an
 * expense, income, a receipt against an invoice or a transfer), or ignored. The narration and
 * reference are sealed; the fingerprint (a keyed hash) is how a re-imported line is spotted.
 *
 * @property int $id
 * @property int $company_id
 * @property int $money_account_id
 * @property int $bank_statement_id
 * @property CarbonImmutable $date
 * @property CarbonImmutable|null $value_date
 * @property string $narration
 * @property string|null $reference
 * @property int $amount_paise
 * @property int|null $balance_paise
 * @property string $fingerprint
 * @property string $status unmatched | matched | ignored
 * @property int|null $journal_entry_id
 * @property string|null $record_type
 * @property int|null $record_id
 * @property int|null $bank_rule_id
 * @property int|null $matched_by
 * @property CarbonImmutable|null $matched_at
 * @property-read MoneyAccount $moneyAccount
 * @property-read JournalEntry|null $journalEntry
 * @property-read BankRule|null $rule
 */
#[Fillable([
    'company_id', 'money_account_id', 'bank_statement_id', 'date', 'value_date', 'narration', 'reference', 'amount_paise', 'balance_paise',
    'fingerprint', 'status', 'journal_entry_id', 'record_type', 'record_id', 'bank_rule_id', 'matched_by', 'matched_at',
])]
class BankLine extends Model
{
    use Audited;
    use BelongsToCompany;
    use EncryptsFields;

    public const string UNMATCHED = 'unmatched';

    public const string MATCHED = 'matched';

    public const string IGNORED = 'ignored';

    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
            'value_date' => 'immutable_date',
            'amount_paise' => 'integer',
            'balance_paise' => 'integer',
            'matched_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /** @return BelongsTo<JournalEntry, $this> */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    /** @return BelongsTo<BankRule, $this> */
    public function rule(): BelongsTo
    {
        return $this->belongsTo(BankRule::class, 'bank_rule_id');
    }

    /** @return MorphTo<Model, $this> */
    public function record(): MorphTo
    {
        return $this->morphTo();
    }

    public function auditLabel(): string
    {
        return 'Bank line of '.$this->date->toDateString();
    }
}
