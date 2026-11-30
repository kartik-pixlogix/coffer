<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\InvoiceSettings;
use App\Models\MoneyAccount;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Invoicing (D170): payment terms, what invoices print (footer, bank details, UPI ID,
 * signatory), the reminder schedule, and the Razorpay keys for payment links. The secrets
 * are write-only: the page only learns whether each is set, and a blank field keeps it.
 */
final class InvoicingController extends Controller
{
    public function index(CurrentCompany $current): Response
    {
        $company = $current->require();
        $s = InvoiceSettings::for($company);

        return Inertia::render('settings/invoicing', [
            'settings' => [
                'paymentTermsDays' => $s->payment_terms_days,
                'footer' => $s->footer,
                'bankDetails' => $s->bank_details,
                'upiVpa' => $s->upi_vpa,
                'signatory' => $s->signatory,
                'remindersEnabled' => $s->reminders_enabled,
                'reminderDays' => $s->reminder_days,
                'receiptsAccountId' => $s->receipts_account_id,
                'razorpayKeyId' => $s->razorpay_key_id,
                'razorpaySecretSet' => $s->razorpay_key_secret !== null,
                'webhookSecretSet' => $s->razorpay_webhook_secret !== null,
                'webhookUrl' => $s->webhook_token === null ? null : route('webhooks.razorpay', $s->webhook_token),
            ],
            'accounts' => MoneyAccount::query()->whereNull('archived_at')->where('currency', 'INR')->orderBy('position')->orderBy('id')->get()
                ->map(fn (MoneyAccount $a) => ['value' => (string) $a->id, 'label' => $a->name])->values(),
        ]);
    }

    public function update(Request $request, CurrentCompany $current): RedirectResponse
    {
        $company = $current->require();
        $data = $request->validate([
            'payment_terms_days' => ['required', 'integer', 'min:0', 'max:365'],
            'footer' => ['nullable', 'string', 'max:300'],
            'bank_details' => ['nullable', 'string', 'max:500'],
            'upi_vpa' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9.\-_]{2,256}@[a-zA-Z]{2,64}$/'],
            'signatory' => ['nullable', 'string', 'max:120'],
            'reminders_enabled' => ['boolean'],
            'reminder_days' => ['required', 'string', 'max:64', 'regex:/^\s*-?\d{1,3}(\s*,\s*-?\d{1,3})*\s*$/'],
            'receipts_account_id' => ['nullable', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)->whereNull('archived_at')],
            'razorpay_key_id' => ['nullable', 'string', 'max:64', 'regex:/^rzp_(test|live)_[A-Za-z0-9]{6,}$/'],
            'razorpay_key_secret' => ['nullable', 'string', 'max:128'],
            'razorpay_webhook_secret' => ['nullable', 'string', 'max:128'],
            'clear_razorpay' => ['boolean'],
        ], [
            'upi_vpa.regex' => 'A UPI ID looks like name@bank.',
            'reminder_days.regex' => 'List days from the due date, separated by commas, like −3, 0, 7, 14. Negative is before it.',
            'razorpay_key_id.regex' => 'A Razorpay key id starts rzp_test_ or rzp_live_.',
        ]);

        $settings = InvoiceSettings::for($company);
        $days = implode(',', array_map('intval', array_map('trim', explode(',', $data['reminder_days']))));
        $fields = [
            'payment_terms_days' => (int) $data['payment_terms_days'],
            'footer' => $data['footer'] ?? null,
            'bank_details' => $data['bank_details'] ?? null,
            'upi_vpa' => $data['upi_vpa'] ?? null,
            'signatory' => $data['signatory'] ?? null,
            'reminders_enabled' => (bool) ($data['reminders_enabled'] ?? false),
            'reminder_days' => $days,
            'receipts_account_id' => $data['receipts_account_id'] ?? null,
        ];

        if ($request->boolean('clear_razorpay')) {
            $fields += ['razorpay_key_id' => null, 'razorpay_key_secret' => null, 'razorpay_webhook_secret' => null];
        } else {
            $fields['razorpay_key_id'] = $data['razorpay_key_id'] ?? null;

            // A blank secret keeps the one already saved.
            foreach (['razorpay_key_secret', 'razorpay_webhook_secret'] as $secret) {
                if (filled($data[$secret] ?? null)) {
                    $fields[$secret] = trim((string) $data[$secret]);
                }
            }
        }

        $settings->fill($fields);
        $settings->webhook_token ??= Str::random(40);
        $settings->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invoicing settings saved']);

        return back();
    }
}
