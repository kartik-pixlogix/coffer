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
 * What's left of an invoice written off as a bad debt (D169): Dr Bad debts (attributed like
 * the invoice's income), Cr the client's receivable. The GST on it stays paid: writing off
 * isn't a credit note. Deleting one reverses its entry.
 *
 * @property int $id
 * @property int $company_id
 * @property int $invoice_id
 * @property CarbonImmutable $written_off_on
 * @property int $amount_paise
 * @property int|null $foreign_minor
 * @property int $settled_paise
 * @property string $reason
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property-read Invoice $invoice
 */
#[Fillable(['company_id', 'invoice_id', 'written_off_on', 'amount_paise', 'foreign_minor', 'settled_paise', 'reason', 'journal_entry_id', 'created_by'])]
class InvoiceWriteOff extends Model
{
    use Audited;
    use BelongsToCompany;
    use HasVoucher;

    protected function casts(): array
    {
        return ['written_off_on' => 'immutable_date', 'amount_paise' => 'integer', 'foreign_minor' => 'integer', 'settled_paise' => 'integer'];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function auditLabel(): string
    {
        return 'Write-off on invoice #'.$this->invoice_id;
    }
}
