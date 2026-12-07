<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Enums\QuoteStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invoicing\QuoteRequest;
use App\Models\Quote;
use App\Models\User;
use App\Services\Invoicing\InvoiceMailer;
use App\Services\Invoicing\InvoicePdf;
use App\Services\Invoicing\InvoicePresenter;
use App\Services\Invoicing\Quotes;
use App\Services\Tax\GstStates;
use App\Support\CurrentCompany;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Quotes (D167): draft, send, accept or decline, and convert into a draft invoice. */
final class QuotesController extends Controller
{
    public function create(Request $request, CurrentCompany $current): Response
    {
        $this->authorizeManage($request);

        return Inertia::render('invoices/editor', [
            'kind' => 'quote',
            'document' => null,
            'presetClientId' => $request->integer('client') ?: null,
            'options' => InvoicePresenter::editorOptions($current->require()),
        ]);
    }

    public function store(QuoteRequest $request, CurrentCompany $current, Quotes $quotes): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $quote = $quotes->save($current->require(), null, $request->fields(), $request->lines(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Quote {$quote->number} saved"]);

        return to_route('quotes.show', $quote);
    }

    public function show(Request $request, Quote $quote): Response
    {
        /** @var User $user */
        $user = $request->user();
        $today = CarbonImmutable::today();
        $quote->load(['client', 'lines']);

        return Inertia::render('invoices/quote', [
            'quote' => [
                ...InvoicePresenter::quoteRow($quote, $today),
                'placeOfSupply' => $quote->place_of_supply === null ? 'Outside India' : GstStates::name($quote->place_of_supply).' ('.$quote->place_of_supply.')',
                'subtotalPaise' => $quote->subtotal_paise,
                'exchangeRate' => $quote->exchange_rate_micro === null ? null : Fx::formatRate($quote->exchange_rate_micro),
                'cgstPaise' => $quote->cgst_paise,
                'sgstPaise' => $quote->sgst_paise,
                'igstPaise' => $quote->igst_paise,
                'notes' => $quote->notes,
                'terms' => $quote->terms,
                'lines' => InvoicePresenter::lines($quote),
                'clientDetail' => InvoicePresenter::clientRow($quote->client),
                'invoiceNumber' => $quote->invoice?->number,
                'editable' => in_array($quote->status, [QuoteStatus::Draft, QuoteStatus::Sent], true),
            ],
            'abilities' => ['manage' => $user->can('action.invoices.manage')],
        ]);
    }

    public function edit(Request $request, Quote $quote, CurrentCompany $current): Response
    {
        $this->authorizeManage($request);
        $quote->load('lines');

        return Inertia::render('invoices/editor', [
            'kind' => 'quote',
            'document' => InvoicePresenter::document($quote),
            'presetClientId' => null,
            'options' => InvoicePresenter::editorOptions($current->require()),
        ]);
    }

    public function update(QuoteRequest $request, Quote $quote, CurrentCompany $current, Quotes $quotes): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $quotes->save($current->require(), $quote, $request->fields(), $request->lines(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Quote {$quote->number} saved"]);

        return to_route('quotes.show', $quote);
    }

    public function destroy(Request $request, Quote $quote, Quotes $quotes): RedirectResponse
    {
        $this->authorizeManage($request);
        $quotes->delete($quote);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Quote {$quote->number} deleted"]);

        return to_route('invoices.index', ['tab' => 'quotes']);
    }

    public function status(Request $request, Quote $quote, Quotes $quotes): RedirectResponse
    {
        $this->authorizeManage($request);
        $status = QuoteStatus::from($request->validate(['status' => ['required', Rule::in(['sent', 'accepted', 'declined'])]])['status']);
        $quotes->mark($quote, $status);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Quote {$quote->number} marked ".strtolower($status->label())]);

        return back();
    }

    public function convert(Request $request, Quote $quote, CurrentCompany $current, Quotes $quotes): RedirectResponse
    {
        $this->authorizeManage($request);
        /** @var User $user */
        $user = $request->user();
        $invoice = $quotes->convert($current->require(), $quote->load('client'), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Quote {$quote->number} copied to a draft invoice"]);

        return to_route('invoices.edit', $invoice);
    }

    public function pdf(Quote $quote, CurrentCompany $current, InvoicePdf $pdf): \Symfony\Component\HttpFoundation\Response
    {
        $body = $pdf->render($current->require(), $quote->load(['client', 'lines']));

        return response($body, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.InvoicePdf::filename($quote).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function send(Request $request, Quote $quote, CurrentCompany $current, InvoiceMailer $mailer): RedirectResponse
    {
        $this->authorizeManage($request);
        $mailer->sendQuote($current->require(), $quote->load('client'));
        Inertia::flash('toast', ['type' => 'success', 'message' => "Quote {$quote->number} emailed to {$quote->client->email}"]);

        return back();
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->can('action.invoices.manage'), 403);
    }
}
