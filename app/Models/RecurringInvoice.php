<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RecurringFrequency;
use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBillingLines;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A retainer billed on a schedule (D168): `coffer:invoices-recurring` raises and issues an
 * invoice from its lines on `next_issue_on`, then moves the date on a month or a quarter.
 * With `auto_send` the invoice is emailed to the client straight away.
 *
 * @property int $id
 * @property int $company_id
 * @property int $client_id
 * @property string $name
 * @property RecurringFrequency $frequency
 * @property CarbonImmutable $next_issue_on
 * @property CarbonImmutable|null $ends_on
 * @property int|null $payment_terms_days
 * @property bool $auto_send
 * @property bool $active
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
 * @property CarbonImmutable|null $last_issued_on
 * @property int|null $created_by
 * @property-read Client $client
 * @property-read Collection<int, BillingLine> $lines
 * @property-read Collection<int, Invoice> $invoices
 */
#[Fillable([
    'company_id', 'client_id', 'name', 'frequency', 'next_issue_on', 'ends_on', 'payment_terms_days', 'auto_send', 'active', 'category_id',
    'project_id', 'brought_in_by', 'notes', 'terms', 'subtotal_paise', 'cgst_paise', 'sgst_paise', 'igst_paise', 'total_paise', 'last_issued_on', 'created_by',
])]
class RecurringInvoice extends Model
{
    use Audited;
    use BelongsToCompany, SoftDeletes;
    use HasBillingLines;

    protected function casts(): array
    {
        return [
            'frequency' => RecurringFrequency::class,
            'next_issue_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'last_issued_on' => 'immutable_date',
            'auto_send' => 'boolean',
            'active' => 'boolean',
            'payment_terms_days' => 'integer',
            'subtotal_paise' => 'integer',
            'cgst_paise' => 'integer',
            'sgst_paise' => 'integer',
            'igst_paise' => 'integer',
            'total_paise' => 'integer',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function auditLabel(): string
    {
        return 'Recurring invoice: '.$this->name;
    }
}
