<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\TdsSection;
use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasVoucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money received against an invoice (D169), with any TDS the client held back: Dr the money
 * account, Dr TDS receivable, Cr the client's receivable. Razorpay receipts carry the gateway's
 * payment id, so a webhook delivered twice records once. Deleting one reverses its entry.
 *
 * @property int $id
 * @property int $company_id
 * @property int $invoice_id
 * @property CarbonImmutable $received_on
 * @property int $amount_paise
 * @property int $tds_paise
 * @property int|null $foreign_minor the amount in the invoice's currency (D173)
 * @property int|null $exchange_rate_micro the rate it came in at
 * @property int $settled_paise what it took off the receivable (at the invoice's rate)
 * @property int $fx_paise realised exchange gain (+) or loss (−)
 * @property TdsSection|null $tds_section
 * @property int $money_account_id
 * @property PaymentMethod $method
 * @property string|null $reference
 * @property string|null $gateway_payment_id
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property-read Invoice $invoice
 * @property-read MoneyAccount $moneyAccount
 */
#[Fillable([
    'company_id', 'invoice_id', 'received_on', 'amount_paise', 'tds_paise', 'tds_section', 'money_account_id', 'method', 'reference',
    'gateway_payment_id', 'journal_entry_id', 'created_by', 'foreign_minor', 'exchange_rate_micro', 'settled_paise', 'fx_paise',
])]
class InvoicePayment extends Model
{
    use Audited;
    use BelongsToCompany;
    use HasVoucher;

    protected function casts(): array
    {
        return [
            'received_on' => 'immutable_date',
            'amount_paise' => 'integer',
            'tds_paise' => 'integer',
            'tds_section' => TdsSection::class,
            'method' => PaymentMethod::class,
            'foreign_minor' => 'integer',
            'exchange_rate_micro' => 'integer',
            'settled_paise' => 'integer',
            'fx_paise' => 'integer',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function moneyAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class);
    }

    /** What it settled: the money received plus the TDS held back. */
    public function settledPaise(): int
    {
        return $this->amount_paise + $this->tds_paise;
    }

    public function auditLabel(): string
    {
        return 'Receipt for invoice #'.$this->invoice_id;
    }
}
