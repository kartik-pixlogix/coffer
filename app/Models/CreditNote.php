<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBillingLines;
use App\Models\Concerns\HasVoucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A credit note against an issued invoice (D169), numbered in the CRN series: it reduces
 * what the client owes and reverses the income and GST it covers (Dr income, Dr GST output,
 * Cr the client's receivable). It can't be edited or deleted; a mistake is put right with
 * a new invoice.
 *
 * @property int $id
 * @property int $company_id
 * @property int $invoice_id
 * @property string $number
 * @property CarbonImmutable $issued_on
 * @property string $reason
 * @property int $subtotal_paise
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $total_paise
 * @property int|null $foreign_total_minor
 * @property int $settled_paise what it took off the receivable
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property-read Invoice $invoice
 * @property-read Collection<int, BillingLine> $lines
 */
#[Fillable([
    'company_id', 'invoice_id', 'number', 'issued_on', 'reason', 'subtotal_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'total_paise',
    'journal_entry_id', 'created_by', 'foreign_total_minor', 'settled_paise',
])]
class CreditNote extends Model
{
    use Audited;
    use BelongsToCompany;
    use HasBillingLines;
    use HasVoucher;

    protected function casts(): array
    {
        return [
            'issued_on' => 'immutable_date',
            'subtotal_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'total_paise' => 'integer',
            'foreign_total_minor' => 'integer',
            'settled_paise' => 'integer',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function auditLabel(): string
    {
        return 'Credit note '.$this->number;
    }
}
