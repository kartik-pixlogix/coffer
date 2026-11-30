<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoicing;

use App\Models\Company;
use App\Models\Quote;

/** Save a quote (D167). It isn't posted, so the category and partner can wait for the invoice. */
final class QuoteRequest extends DocumentRequest
{
    protected bool $needsCategory = false;

    protected function documentRules(Company $company): array
    {
        return [
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'issue_date.required' => 'Pick the quote date.',
            'valid_until.after_or_equal' => 'A quote can’t expire before its date.',
        ];
    }

    protected function current(): ?object
    {
        $quote = $this->route('quote');

        return $quote instanceof Quote ? $quote : null;
    }

    /** @return array<string, mixed> */
    public function fields(): array
    {
        return [
            ...$this->shared(),
            'issue_date' => $this->dateField('issue_date')?->toDateString(),
            'valid_until' => $this->dateField('valid_until')?->toDateString(),
        ];
    }
}
