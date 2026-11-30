<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoicing;

use App\Enums\RecurringFrequency;
use App\Models\Company;
use App\Models\RecurringInvoice;
use App\Support\BooksWindow;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Save a recurring invoice (D168): its name, how often, the next issue date and when it ends. */
final class RecurringInvoiceRequest extends DocumentRequest
{
    protected function documentRules(Company $company): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'frequency' => ['required', Rule::enum(RecurringFrequency::class)],
            'next_issue_on' => ['required', 'date_format:Y-m-d', BooksWindow::rule($company), function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && preg_match('/^\d{4}-\d{2}-(\d{2})$/', $value, $m) === 1 && (int) $m[1] > 28) {
                    $fail('Pick a day from the 1st to the 28th, so every month has it.');
                }
            }],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:next_issue_on'],
            'payment_terms_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'auto_send' => ['boolean'],
            'active' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'name.required' => 'Name the retainer, like “Monthly retainer”.',
            'next_issue_on.required' => 'Pick when the next invoice goes out.',
            'ends_on.after_or_equal' => 'It can’t end before the next invoice.',
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            // Retainers stay in rupees for now (D173).
            if (! $validator->errors()->has('client_id') && $this->filled('client_id') && ! $this->currency()->isHome()) {
                $validator->errors()->add('client_id', 'Recurring invoices are in rupees for now. Pick a client billed in INR.');

                return;
            }

            foreach (parent::after() as $check) {
                $check($validator);
            }
        }];
    }

    protected function current(): ?object
    {
        $recurring = $this->route('recurring');

        return $recurring instanceof RecurringInvoice ? $recurring : null;
    }

    /** @return array<string, mixed> */
    public function fields(): array
    {
        $shared = $this->shared();
        unset($shared['supply'], $shared['place_of_supply'], $shared['currency'], $shared['exchange_rate_micro'], $shared['foreign_total_minor']);

        return [
            ...$shared,
            'name' => trim($this->string('name')->toString()),
            'frequency' => $this->string('frequency')->toString(),
            'next_issue_on' => $this->dateField('next_issue_on')?->toDateString(),
            'ends_on' => $this->dateField('ends_on')?->toDateString(),
            'payment_terms_days' => $this->filled('payment_terms_days') ? $this->integer('payment_terms_days') : null,
            'auto_send' => $this->boolean('auto_send'),
            'active' => $this->has('active') ? $this->boolean('active') : true,
        ];
    }
}
