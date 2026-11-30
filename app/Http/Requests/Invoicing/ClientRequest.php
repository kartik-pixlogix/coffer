<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoicing;

use App\Enums\ClientKind;
use App\Enums\Currency;
use App\Services\Tax\GstStates;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit a client (D165). A registered client needs a valid GSTIN (its state comes from
 * the first two digits) and an address, which Rule 46 prints on the invoice; anyone else in
 * India needs a state for the place of supply; a client abroad needs a country.
 */
final class ClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('action.invoices.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'gstin' => is_string($this->input('gstin')) ? strtoupper((string) preg_replace('/\s+/', '', $this->input('gstin'))) : null,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'legal_name' => ['nullable', 'string', 'max:160'],
            'kind' => ['required', Rule::enum(ClientKind::class)],
            'gstin' => ['nullable', 'required_if:kind,registered', 'regex:'.GstStates::GSTIN_PATTERN, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && $value !== '' && GstStates::ofGstin($value) === null) {
                    $fail('The first two digits of a GSTIN are its state code.');
                }
            }],
            'state_code' => ['nullable', 'required_if:kind,unregistered', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && $value !== '' && ! GstStates::exists(is_string($value) ? $value : null)) {
                    $fail('Pick a state.');
                }
            }],
            'country' => ['nullable', 'required_if:kind,foreign', 'string', 'max:64'],
            'currency' => ['nullable', Rule::enum(Currency::class)],
            'billing_address' => ['nullable', 'required_if:kind,registered', 'string', 'max:500'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:160'],
            'cc_emails' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                foreach (array_filter(array_map('trim', explode(',', is_string($value) ? $value : ''))) as $email) {
                    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                        $fail("“{$email}” isn’t an email address.");

                        return;
                    }
                }
            }],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9+\-\s()]{6,20}$/'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Add the client’s name.',
            'gstin.required_if' => 'Enter the client’s GSTIN.',
            'gstin.regex' => 'A GSTIN is 15 characters, like 27ABCDE1234F1Z5.',
            'state_code.required_if' => 'Pick the client’s state: it decides CGST + SGST or IGST.',
            'country.required_if' => 'Add the client’s country.',
            'billing_address.required_if' => 'Add the billing address: GST invoices to a registered client print it.',
            'phone.regex' => 'Enter a phone number.',
            'payment_terms_days.max' => 'Payment terms are up to 365 days.',
        ];
    }

    /** @return array<string, mixed> the client's fields */
    public function fields(): array
    {
        $kind = ClientKind::from($this->string('kind')->toString());
        $text = fn (string $key): ?string => $this->filled($key) ? trim($this->string($key)->toString()) : null;
        $gstin = $kind === ClientKind::Registered ? $text('gstin') : null;

        return [
            'name' => trim($this->string('name')->toString()),
            'legal_name' => $text('legal_name'),
            'kind' => $kind,
            'gstin' => $gstin,
            'state_code' => match ($kind) {
                ClientKind::Registered => $gstin === null ? null : GstStates::ofGstin($gstin),
                ClientKind::Unregistered => $text('state_code'),
                ClientKind::Foreign => null,
            },
            'country' => $kind === ClientKind::Foreign ? $text('country') : 'India',
            // Clients in India are billed in rupees; one abroad can be billed in its own currency.
            'currency' => $kind === ClientKind::Foreign ? ($text('currency') ?? 'INR') : 'INR',
            'billing_address' => $text('billing_address'),
            'contact_name' => $text('contact_name'),
            'email' => $text('email'),
            'cc_emails' => $text('cc_emails'),
            'phone' => $text('phone'),
            'payment_terms_days' => $this->filled('payment_terms_days') ? $this->integer('payment_terms_days') : null,
            'notes' => $text('notes'),
        ];
    }
}
