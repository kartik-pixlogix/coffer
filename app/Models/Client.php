<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ClientKind;
use App\Enums\Currency;
use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\EncryptsFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A customer the company invoices (D165): a GST-registered business (B2B, with a GSTIN whose
 * first two digits are its state), anyone else in India (B2C, with a state), or a client
 * abroad (export). The GSTIN, address, email, CC list, phone and notes are sealed (D149); the
 * GSTIN also has a blind index so duplicates can be found without opening every row.
 *
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string|null $legal_name
 * @property ClientKind $kind
 * @property string|null $gstin
 * @property string|null $gstin_index
 * @property string|null $state_code
 * @property string|null $country
 * @property Currency $currency what its invoices are billed in (D173)
 * @property string|null $billing_address
 * @property string|null $contact_name
 * @property string|null $email
 * @property string|null $cc_emails comma-separated
 * @property string|null $phone
 * @property int|null $payment_terms_days
 * @property string|null $notes
 * @property CarbonImmutable|null $archived_at
 * @property int|null $created_by
 * @property-read Collection<int, Invoice> $invoices
 */
#[Fillable([
    'company_id', 'name', 'legal_name', 'kind', 'gstin', 'gstin_index', 'state_code', 'country', 'currency', 'billing_address',
    'contact_name', 'email', 'cc_emails', 'phone', 'payment_terms_days', 'notes', 'archived_at', 'created_by',
])]
class Client extends Model
{
    use Audited;
    use BelongsToCompany, SoftDeletes;
    use EncryptsFields;

    protected function casts(): array
    {
        return [
            'kind' => ClientKind::class,
            'currency' => Currency::class,
            'payment_terms_days' => 'integer',
            'archived_at' => 'immutable_datetime',
        ];
    }

    protected $attributes = ['currency' => 'INR'];

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** The name printed on invoices. */
    public function billingName(): string
    {
        return $this->legal_name ?? $this->name;
    }

    /** @return list<string> the billing email first, then the CCs */
    public function recipients(): array
    {
        $cc = array_filter(array_map('trim', explode(',', (string) $this->cc_emails)), fn (string $e) => $e !== '');

        return array_values(array_unique(array_filter([$this->email, ...$cc], fn (?string $e) => $e !== null && $e !== '')));
    }

    public function auditLabel(): string
    {
        return 'Client: '.$this->name;
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['gstin_index'];
    }
}
