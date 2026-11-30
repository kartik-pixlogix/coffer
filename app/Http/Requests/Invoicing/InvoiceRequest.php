<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoicing;

use App\Models\Company;
use App\Models\Invoice;
use App\Support\BooksWindow;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;

/** Save a draft invoice (D166). Issued invoices can't be edited: the controller refuses them first. */
final class InvoiceRequest extends DocumentRequest
{
    protected function documentRules(Company $company): array
    {
        return [
            'issue_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today()->addYear()->toDateString(), BooksWindow::rule($company)],
            'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'issue_date.required' => 'Pick the invoice date.',
            'issue_date.after_or_equal' => BooksWindow::message(app(CurrentCompany::class)->require()),
            'due_date.required' => 'Pick the due date.',
            'due_date.after_or_equal' => 'The due date can’t be before the invoice date.',
        ];
    }

    protected function current(): ?object
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice ? $invoice : null;
    }

    /** @return array<string, mixed> */
    public function fields(): array
    {
        return [
            ...$this->shared(),
            'export_option' => $this->exportOption(),
            'issue_date' => $this->dateField('issue_date')?->toDateString(),
            'due_date' => $this->dateField('due_date')?->toDateString(),
        ];
    }
}
