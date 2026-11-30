<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBillingLines;
use App\Models\Concerns\HasVoucher;
use App\Support\Fx;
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
 * @property Currency $currency
 * @property int|null $exchange_rate_micro rupees per unit in millionths (D171)
 * @property string|null $export_option lut | igst (D174)
 * @property int|null $lut_id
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
 * @property int|null $foreign_total_minor what the client is billed, in its currency
 * @property int $payable_paise what went on the receivable at issue (the total, less IGST claimed back on an export)
 * @property int $settled_paise what receipts, credit notes and write-offs took off it
 * @property int $settled_minor the same in the invoice's currency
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
    'company_id', 'client_id', 'number', 'status', 'issue_date', 'due_date', 'supply', 'place_of_supply', 'currency', 'exchange_rate_micro', 'export_option', 'lut_id',
    'category_id', 'project_id', 'brought_in_by', 'notes', 'terms', 'subtotal_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'total_paise',
    'foreign_total_minor', 'payable_paise', 'settled_paise', 'settled_minor', 'received_paise',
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
            'currency' => Currency::class,
            'exchange_rate_micro' => 'integer',
            'foreign_total_minor' => 'integer',
            'payable_paise' => 'integer',
            'settled_paise' => 'integer',
            'settled_minor' => 'integer',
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

    protected $attributes = ['currency' => 'INR'];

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

    /**
     * What is still on the client's receivable, in rupees: what was booked at issue less what
     * receipts (with TDS held back), credit notes and write-offs took off it (D173).
     */
    public function balance(): int
    {
        return $this->isDraft() ? 0 : $this->payable_paise - $this->settled_paise;
    }

    /** What the client still owes in the invoice's currency; null for a rupee invoice. */
    public function foreignBalance(): ?int
    {
        return $this->isForeign() ? ($this->isDraft() ? 0 : (int) $this->foreign_total_minor - $this->settled_minor) : null;
    }

    public function isForeign(): bool
    {
        return ! $this->currency->isHome();
    }

    /** IGST charged on an export but claimed back, not billed (D174). */
    public function refundableIgst(): int
    {
        return $this->export_option === 'igst' ? $this->igst_paise : 0;
    }

    /** What the client pays, in rupees: the total less IGST claimed back. */
    public function billedPaise(): int
    {
        return $this->total_paise - $this->refundableIgst();
    }

    /** "$3,600.00" or "₹1,18,000": an amount in the invoice's currency. */
    public function money(int $minor): string
    {
        return Fx::format($minor, $this->currency);
    }

    /** What is still owed, written in the invoice's currency. */
    public function owedLabel(): string
    {
        return $this->money($this->foreignBalance() ?? $this->balance());
    }

    public function state(?CarbonImmutable $today = null): InvoiceStatus
    {
        if ($this->isDraft()) {
            return InvoiceStatus::Draft;
        }

        $today ??= CarbonImmutable::today();
        $settled = $this->received_paise + $this->tds_paise;

        return match (true) {
            $this->balance() <= 0 && $this->credited_paise >= $this->billedPaise() => InvoiceStatus::Credited,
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
