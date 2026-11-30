<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\EncryptsFields;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A company's invoicing settings (D170): default payment terms, the footer and bank details
 * printed on invoices, a UPI ID for the QR code, who signs, the reminder schedule (days from
 * the due date: −3 is three days before) and the Razorpay keys for payment links. The bank
 * details and Razorpay secrets are sealed (D149) and never sent to the browser.
 *
 * @property int $id
 * @property int $company_id
 * @property int $payment_terms_days
 * @property string|null $footer
 * @property string|null $bank_details
 * @property string|null $upi_vpa
 * @property string|null $signatory
 * @property bool $reminders_enabled
 * @property string $reminder_days "-3,0,7,14,30"
 * @property int|null $receipts_account_id where Razorpay receipts are recorded
 * @property string|null $razorpay_key_id
 * @property string|null $razorpay_key_secret
 * @property string|null $razorpay_webhook_secret
 * @property string|null $webhook_token the webhook URL's secret path segment
 * @property-read MoneyAccount|null $receiptsAccount
 */
#[Fillable([
    'company_id', 'payment_terms_days', 'footer', 'bank_details', 'upi_vpa', 'signatory', 'reminders_enabled', 'reminder_days',
    'receipts_account_id', 'razorpay_key_id', 'razorpay_key_secret', 'razorpay_webhook_secret', 'webhook_token',
])]
class InvoiceSettings extends Model
{
    use Audited;
    use BelongsToCompany;
    use EncryptsFields;

    public const string DEFAULT_REMINDERS = '-3,0,7,14,30';

    protected $table = 'invoice_settings';

    protected function casts(): array
    {
        return ['payment_terms_days' => 'integer', 'reminders_enabled' => 'boolean'];
    }

    /** The company's settings, with the defaults until someone saves them. */
    public static function for(Company $company): self
    {
        /** @var self|null $row */
        $row = self::query()->withoutGlobalScope('company')->where('company_id', $company->id)->first();

        return $row ?? new self(['company_id' => $company->id, 'payment_terms_days' => 15, 'reminders_enabled' => true, 'reminder_days' => self::DEFAULT_REMINDERS]);
    }

    /** @return BelongsTo<MoneyAccount, $this> */
    public function receiptsAccount(): BelongsTo
    {
        return $this->belongsTo(MoneyAccount::class, 'receipts_account_id');
    }

    /** @return list<int> reminder offsets in days from the due date, in order */
    public function reminderOffsets(): array
    {
        $days = array_map('intval', array_filter(array_map('trim', explode(',', $this->reminder_days)), fn (string $d) => preg_match('/^-?\d{1,3}$/', $d) === 1));
        sort($days);

        return array_values(array_unique($days));
    }

    public function razorpayReady(): bool
    {
        return $this->razorpay_key_id !== null && $this->razorpay_key_secret !== null;
    }

    public function auditLabel(): string
    {
        return 'Invoice settings';
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['razorpay_key_secret', 'razorpay_webhook_secret', 'webhook_token', 'bank_details'];
    }
}
