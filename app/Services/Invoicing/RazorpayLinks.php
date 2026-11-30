<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceSettings;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Razorpay payment links for invoices (D169), with each company's own keys (Settings ›
 * Invoicing), so the money lands in the company's Razorpay account. A link asks for what is
 * still owed and accepts UPI, cards and netbanking; Razorpay's own SMS and emails are off,
 * since Coffer sends the invoice. The receipt is recorded by the webhook (RazorpayWebhook).
 * [VERIFY] against Razorpay test mode once the owner adds test keys.
 */
final class RazorpayLinks
{
    public function create(Company $company, Invoice $invoice): string
    {
        $settings = InvoiceSettings::for($company);

        if (! $settings->razorpayReady()) {
            throw ValidationException::withMessages(['payment_link' => 'Add your Razorpay keys in Settings › Invoicing first.']);
        }

        if ($invoice->isDraft() || $invoice->balance() <= 0) {
            throw ValidationException::withMessages(['payment_link' => 'Only an issued invoice with something owed can take a payment link.']);
        }

        // Payment links stay in rupees (D173): a client abroad pays by bank transfer.
        if ($invoice->isForeign()) {
            throw ValidationException::withMessages(['payment_link' => 'Payment links are for rupee invoices. A '.$invoice->currency->value.' invoice is paid by bank transfer.']);
        }

        $client = $invoice->client;
        $response = $this->http($settings)->post('payment_links', array_filter([
            'amount' => $invoice->balance(),
            'currency' => 'INR',
            'accept_partial' => false,
            // Razorpay wants a reference unique per link; a link made again gets a suffix.
            'reference_id' => substr(($invoice->number ?? 'INV').'-'.now()->format('ymdHis'), 0, 40),
            'description' => mb_substr("Invoice {$invoice->number} from {$company->name}", 0, 2048),
            'customer' => array_filter(['name' => $client->billingName(), 'email' => $client->email, 'contact' => $client->phone]),
            'notify' => ['sms' => false, 'email' => false],
            'reminder_enable' => false,
            'notes' => ['coffer_company' => (string) $company->id, 'coffer_invoice' => (string) $invoice->id],
        ], fn ($v) => $v !== []));

        if ($response->failed()) {
            Log::warning('Razorpay payment link failed', ['company' => $company->id, 'invoice' => $invoice->id, 'status' => $response->status()]);

            throw ValidationException::withMessages(['payment_link' => 'Razorpay didn’t create the link ('.($response->json('error.description') ?? 'HTTP '.$response->status()).'). Check the keys in Settings › Invoicing.']);
        }

        $id = (string) $response->json('id');
        $url = (string) $response->json('short_url');
        $invoice->update(['payment_link_id' => $id, 'payment_link_url' => $url]);

        return $url;
    }

    /** Cancels an invoice's link once it's settled. Failures are logged, not raised. */
    public function cancel(Company $company, Invoice $invoice): void
    {
        $settings = InvoiceSettings::for($company);

        if (! $settings->razorpayReady() || $invoice->payment_link_id === null) {
            return;
        }

        try {
            $this->http($settings)->post("payment_links/{$invoice->payment_link_id}/cancel")->throw();
            $invoice->update(['payment_link_url' => null]);
        } catch (Throwable $e) {
            Log::warning('Razorpay link not cancelled', ['company' => $company->id, 'invoice' => $invoice->id, 'error' => $e->getMessage()]);
        }
    }

    /** Razorpay signs each webhook body with the webhook secret (HMAC-SHA256, hex). */
    public static function verify(string $body, string $signature, string $secret): bool
    {
        return $signature !== '' && $secret !== '' && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    private function http(InvoiceSettings $settings): PendingRequest
    {
        return Http::baseUrl((string) config('services.razorpay.base', 'https://api.razorpay.com/v1/'))
            ->withBasicAuth((string) $settings->razorpay_key_id, (string) $settings->razorpay_key_secret)
            ->acceptJson()->asJson()->timeout(15);
    }
}
