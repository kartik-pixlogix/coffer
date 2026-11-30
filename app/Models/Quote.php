<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Currency;
use App\Enums\QuoteStatus;
use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBillingLines;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A quote (estimate) for a client (D167): numbered QT/2026-27/0001 when created, never posted.
 * Accepting it converts it into a draft invoice with the same lines.
 *
 * @property int $id
 * @property int $company_id
 * @property int $client_id
 * @property string $number
 * @property QuoteStatus $status
 * @property CarbonImmutable $issue_date
 * @property CarbonImmutable|null $valid_until
 * @property string $supply
 * @property string|null $place_of_supply
 * @property int|null $category_id
 * @property int|null $project_id
 * @property int|null $brought_in_by
 * @property string|null $notes
 * @property string|null $terms
 * @property int $subtotal_paise
 * @property int $cgst_paise
 * @property int $sgst_paise
 * @property int $igst_paise
 * @property int $total_paise
 * @property Currency $currency
 * @property int|null $exchange_rate_micro
 * @property int|null $foreign_total_minor
 * @property int|null $invoice_id
 * @property CarbonImmutable|null $sent_at
 * @property int|null $created_by
 * @property-read Client $client
 * @property-read Invoice|null $invoice
 * @property-read Collection<int, BillingLine> $lines
 */
#[Fillable([
    'company_id', 'client_id', 'number', 'status', 'issue_date', 'valid_until', 'supply', 'place_of_supply', 'category_id', 'project_id',
    'brought_in_by', 'notes', 'terms', 'subtotal_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'total_paise', 'invoice_id', 'sent_at', 'created_by',
    'currency', 'exchange_rate_micro', 'foreign_total_minor',
])]
class Quote extends Model
{
    use Audited;
    use BelongsToCompany, SoftDeletes;
    use HasBillingLines;

    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
            'issue_date' => 'immutable_date',
            'valid_until' => 'immutable_date',
            'subtotal_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'total_paise' => 'integer',
            'currency' => Currency::class,
            'exchange_rate_micro' => 'integer',
            'foreign_total_minor' => 'integer',
            'sent_at' => 'immutable_datetime',
        ];
    }

    protected $attributes = ['currency' => 'INR'];

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isExpired(?CarbonImmutable $today = null): bool
    {
        return $this->valid_until !== null && in_array($this->status, [QuoteStatus::Draft, QuoteStatus::Sent], true)
            && $this->valid_until->lt($today ?? CarbonImmutable::today());
    }

    public function auditLabel(): string
    {
        return 'Quote '.$this->number;
    }
}
