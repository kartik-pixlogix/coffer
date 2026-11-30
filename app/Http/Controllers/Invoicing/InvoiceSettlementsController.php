<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Enums\PaymentMethod;
use App\Enums\TdsSection;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invoicing\PaymentRequest;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceWriteOff;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Services\Invoicing\InvoicePdf;
use App\Services\Invoicing\Invoices;
use App\Support\CurrentCompany;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What settles an invoice (D169): receipts ("Create, issue and send"), credit notes and
 * write-offs ("Issue credit notes and write off invoices", Admin-only by default).
 */
final class InvoiceSettlementsController extends Controller
{
    public function storePayment(PaymentRequest $request, Invoice $invoice, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $tds = $request->integer('tds_paise');
        $payment = $invoices->receive(
            $current->require(), $invoice->load('client'),
            CarbonImmutable::parse($request->string('received_on')->toString()),
            $request->integer('amount_paise'), $tds,
            $tds > 0 ? TdsSection::tryFrom($request->string('tds_section')->toString()) : null,
            MoneyAccount::query()->findOrFail($request->integer('money_account_id')),
            PaymentMethod::from($request->string('method')->toString()),
            $request->filled('reference') ? trim($request->string('reference')->toString()) : null,
            $user,
            foreignMinor: $request->filled('foreign_minor') ? $request->integer('foreign_minor') : null,
        );

        $received = $payment->foreign_minor !== null ? $invoice->money($payment->foreign_minor) : Money::format($payment->amount_paise);
        Inertia::flash('toast', ['type' => 'success', 'message' => $received.' received against '.$invoice->number]);

        return back();
    }

    public function destroyPayment(Request $request, Invoice $invoice, InvoicePayment $payment, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        abort_unless($request->user()?->can('action.invoices.manage'), 403);
        abort_unless($payment->invoice_id === $invoice->id, 404);
        /** @var User $user */
        $user = $request->user();
        $invoices->deletePayment($current->require(), $payment, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment deleted; its entry was reversed']);

        return back();
    }

    public function storeCreditNote(Request $request, Invoice $invoice, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        abort_unless($request->user()?->can('action.invoices.adjust'), 403);
        $data = $request->validate([
            'issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:160'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*' => ['integer', 'min:0', 'max:'.Money::maxPaise()],
        ], [
            'issued_on.required' => 'Pick the credit note’s date.',
            'reason.required' => 'Say why, like “Discount agreed” or “Invoice cancelled”.',
            'lines.required' => 'Pick at least one line to credit.',
        ]);

        /** @var User $user */
        $user = $request->user();
        $credits = [];

        foreach ($data['lines'] as $lineId => $amount) {
            $credits[(int) $lineId] = (int) $amount;
        }

        $note = $invoices->credit($current->require(), $invoice->load(['client', 'lines']), CarbonImmutable::parse($data['issued_on']), trim($data['reason']), $credits, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Credit note {$note->number} issued"]);

        return back();
    }

    public function creditNotePdf(Invoice $invoice, CreditNote $creditNote, CurrentCompany $current, InvoicePdf $pdf): Response
    {
        abort_unless($creditNote->invoice_id === $invoice->id, 404);
        $body = $pdf->render($current->require(), $creditNote->load(['lines', 'invoice.client']));

        return response($body, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.InvoicePdf::filename($creditNote).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function storeWriteOff(Request $request, Invoice $invoice, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        abort_unless($request->user()?->can('action.invoices.adjust'), 403);
        $data = $request->validate([
            'written_off_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.$invoice->issue_date->toDateString()],
            'amount_paise' => ['required', 'integer', 'min:1', 'max:'.Money::maxPaise()],
            'reason' => ['required', 'string', 'max:160'],
        ], [
            'written_off_on.after_or_equal' => 'A write-off can’t come before the invoice.',
            'reason.required' => 'Say why it won’t be paid.',
        ]);

        /** @var User $user */
        $user = $request->user();
        // A foreign-currency invoice's write-off is typed in its currency (D173).
        $invoices->writeOff($current->require(), $invoice->load('client'), CarbonImmutable::parse($data['written_off_on']), (int) $data['amount_paise'], trim($data['reason']), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => $invoice->money((int) $data['amount_paise']).' written off']);

        return back();
    }

    public function destroyWriteOff(Request $request, Invoice $invoice, InvoiceWriteOff $writeOff, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        abort_unless($request->user()?->can('action.invoices.adjust'), 403);
        abort_unless($writeOff->invoice_id === $invoice->id, 404);
        /** @var User $user */
        $user = $request->user();
        $invoices->deleteWriteOff($current->require(), $writeOff, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Write-off deleted; its entry was reversed']);

        return back();
    }
}
