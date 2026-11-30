<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBillingLines;
use App\Models\Concerns\HasVoucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A sales invoice (D166). A draft can be edited or deleted; issuing it takes the next number
 * in the INV series (the GST serial, gapless per year) and posts Dr the client's receivable,
 * Cr income at the taxable value and GST output. After that it never changes: receipts,
 * credit notes and write-offs settle it, and its status follows from them.
 *
 * @property int $id
 * @property int $company_id
 * @property int $client_id
 * @property string|null $number
 * @property string $status draft or issued
 * @property CarbonImmutable $issue_date
 * @property CarbonImmutable $due_date
 * @property string $supply
 * @property string|null $place_of_supply
 * @property int $category_id
 * @property int|null $project_id
 * @property int|null $brought_in_by
 * @property string|null $notes
 * @property string|null $terms
 * @property int $subtotal_paise
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $total_paise
 * @property int $received_paise
 * @property int $tds_paise
 * @property int $credited_paise
 * @property int $written_off_paise
 * @property int|null $quote_id
 * @property int|null $recurring_invoice_id
 * @property int|null $journal_entry_id
 * @property string|null $payment_link_id
 * @property string|null $payment_link_url
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $last_reminder_at
 * @property int $reminders_sent
 * @property int|null $issued_by
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property-read Client $client
 * @property-read Category $category
 * @property-read Project|null $project
 * @property-read Partner|null $broughtInBy
 * @property-read Collection<int, BillingLine> $lines
 * @property-read Collection<int, InvoicePayment> $payments
 * @property-read Collection<int, CreditNote> $creditNotes
 * @property-read Collection<int, InvoiceWriteOff> $writeOffs
 */
#[Fillable([
    'company_id', 'client_id', 'number', 'status', 'issue_date', 'due_date', 'supply', 'place_of_supply', 'category_id', 'project_id',
    'brought_in_by', 'notes', 'terms', 'subtotal_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'total_paise', 'received_paise',
    'tds_paise', 'credited_paise', 'written_off_paise', 'quote_id', 'recurring_invoice_id', 'journal_entry_id', 'payment_link_id',
    'payment_link_url', 'sent_at', 'last_reminder_at', 'reminders_sent', 'issued_by', 'created_by',
])]
class Invoice extends Model
{
    use Audited;
    use BelongsToCompany, SoftDeletes;
    use HasBillingLines;
    use HasVoucher;

    protected function casts(): array
    {
        return [
            'issue_date' => 'immutable_date',
            'due_date' => 'immutable_date',
            'subtotal_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'total_paise' => 'integer',
            'received_paise' => 'integer',
            'tds_paise' => 'integer',
            'credited_paise' => 'integer',
            'written_off_paise' => 'integer',
            'reminders_sent' => 'integer',
            'sent_at' => 'immutable_datetime',
            'last_reminder_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Partner, $this> */
    public function broughtInBy(): BelongsTo
    {
        return $this->belongsTo(Partner::class, 'brought_in_by');
    }

    /** @return HasMany<InvoicePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('received_on')->orderBy('id');
    }

    /** @return HasMany<CreditNote, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class)->orderBy('issued_on')->orderBy('id');
    }

    /** @return HasMany<InvoiceWriteOff, $this> */
    public function writeOffs(): HasMany
    {
        return $this->hasMany(InvoiceWriteOff::class)->orderBy('written_off_on')->orderBy('id');
    }

    public function isDraft(): bool
    {
        return $this->status === InvoiceStatus::Draft->value;
    }

    /** What the client still owes: the total less receipts, TDS they held back, credit notes and write-offs. */
    public function balance(): int
    {
        return $this->isDraft() ? 0 : $this->total_paise - $this->received_paise - $this->tds_paise - $this->credited_paise - $this->written_off_paise;
    }

    public function state(?CarbonImmutable $today = null): InvoiceStatus
    {
        if ($this->isDraft()) {
            return InvoiceStatus::Draft;
        }

        $today ??= CarbonImmutable::today();
        $settled = $this->received_paise + $this->tds_paise;

        return match (true) {
            $this->balance() <= 0 && $this->credited_paise >= $this->total_paise => InvoiceStatus::Credited,
            $this->balance() <= 0 && $this->written_off_paise > 0 && $settled === 0 => InvoiceStatus::WrittenOff,
            $this->balance() <= 0 => InvoiceStatus::Paid,
            $this->due_date->lt($today) => InvoiceStatus::Overdue,
            $settled > 0 => InvoiceStatus::PartPaid,
            default => InvoiceStatus::Issued,
        };
    }

    /** Days past the due date (0 when not yet due). */
    public function daysOverdue(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();

        return $this->due_date->lt($today) ? (int) $this->due_date->diffInDays($today) : 0;
    }

    public function auditLabel(): string
    {
        return $this->number !== null ? 'Invoice '.$this->number : 'Draft invoice';
    }
}
