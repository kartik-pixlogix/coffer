<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\PaymentMethod;
use App\Ledger\ChartOfAccounts;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceSettings;
use App\Models\MoneyAccount;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * `payment_link.paid` from Razorpay (D169): records the receipt against the invoice the link
 * was made for, into the account chosen in Settings › Invoicing (else the company account),
 * dated when the client paid (IST). The gateway's payment id makes a repeated delivery a
 * no-op. Razorpay's fee is taken when it settles to the bank; it shows up in the bank import
 * (Phase 15) as an expense. [VERIFY] the event payload against test mode.
 */
final class RazorpayWebhook
{
    public function __construct(
        private readonly Invoices $invoices,
        private readonly ChartOfAccounts $chart,
        private readonly CurrentCompany $current,
    ) {}

    /**
     * @param  array<string, mixed>  $event
     * @return string what happened, for the log and the response
     */
    public function handle(InvoiceSettings $settings, array $event): string
    {
        if (($event['event'] ?? null) !== 'payment_link.paid') {
            return 'ignored';
        }

        $link = data_get($event, 'payload.payment_link.entity');
        $payment = data_get($event, 'payload.payment.entity');

        if (! is_array($link) || ! is_array($payment) || ! is_string($link['id'] ?? null) || ! is_string($payment['id'] ?? null)) {
            return 'malformed';
        }

        /** @var Company $company */
        $company = Company::query()->findOrFail($settings->company_id);

        return $this->current->run($company, function () use ($company, $settings, $link, $payment): string {
            if (InvoicePayment::query()->where('gateway_payment_id', $payment['id'])->exists()) {
                return 'duplicate';
            }

            $invoice = Invoice::query()->where('payment_link_id', $link['id'])->first();

            if ($invoice === null) {
                Log::warning('Razorpay payment for an unknown link', ['company' => $company->id, 'link' => $link['id']]);

                return 'unknown link';
            }

            $into = $settings->receipts_account_id === null ? null : MoneyAccount::query()->whereNull('archived_at')->find($settings->receipts_account_id);
            $into ??= $this->chart->companyAccount($company);
            $paidAt = is_numeric($payment['created_at'] ?? null) ? CarbonImmutable::createFromTimestamp((int) $payment['created_at'], 'Asia/Kolkata') : CarbonImmutable::now('Asia/Kolkata');
            $amount = is_numeric($payment['amount'] ?? null) ? (int) $payment['amount'] : 0;

            if ($amount <= 0) {
                return 'malformed';
            }

            $this->invoices->receive($company, $invoice, $paidAt->startOfDay(), $amount, 0, null, $into, PaymentMethod::Razorpay,
                is_string($payment['method'] ?? null) ? 'Razorpay '.$payment['method'] : 'Razorpay', null, $payment['id'], allowOverpay: true);

            return 'recorded';
        });
    }
}
