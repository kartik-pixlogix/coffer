<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoicing;

use App\Enums\PaymentMethod;
use App\Enums\TdsSection;
use App\Models\Invoice;
use App\Support\CurrentCompany;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Record money received against an invoice (D169), with any TDS the client held back. */
final class PaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('action.invoices.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $company = app(CurrentCompany::class)->require();
        $invoice = $this->route('invoice');
        $issued = $invoice instanceof Invoice ? $invoice->issue_date->toDateString() : null;

        return [
            'received_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', ...($issued === null ? [] : ['after_or_equal:'.$issued])],
            'amount_paise' => ['required', 'integer', 'min:1', 'max:'.Money::maxPaise()],
            'tds_paise' => ['nullable', 'integer', 'min:0', 'max:'.Money::maxPaise()],
            // A foreign-currency invoice (D173): the amount in its currency; Invoices::receive needs it.
            'foreign_minor' => ['nullable', 'integer', 'min:1', 'max:'.Money::MAX_PAISE],
            // A section is needed with TDS; Invoices::receive says so.
            'tds_section' => ['nullable', Rule::enum(TdsSection::class)],
            'money_account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)->whereNull('archived_at')],
            'method' => ['required', Rule::in(array_map(fn (PaymentMethod $m) => $m->value, array_filter(PaymentMethod::cases(), fn (PaymentMethod $m) => $m !== PaymentMethod::Razorpay)))],
            'reference' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'received_on.required' => 'Pick the date it arrived.',
            'received_on.before_or_equal' => 'That date is in the future.',
            'received_on.after_or_equal' => 'A payment can’t come before the invoice.',
            'amount_paise.required' => 'Enter the amount received.',
            'amount_paise.min' => 'Enter the amount received.',
            'money_account_id.required' => 'Pick the account it went into.',
            'money_account_id.exists' => 'Pick an active account.',
        ];
    }
}
