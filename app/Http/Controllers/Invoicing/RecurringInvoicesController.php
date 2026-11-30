<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Invoicing\RecurringInvoiceRequest;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Services\Invoicing\InvoicePresenter;
use App\Services\Invoicing\RecurringInvoices;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Recurring invoices (D168): retainers raised by `coffer:invoices-recurring`. */
final class RecurringInvoicesController extends Controller
{
    public function create(Request $request, CurrentCompany $current): Response
    {
        $this->authorizeManage($request);

        return Inertia::render('invoices/editor', [
            'kind' => 'recurring',
            'document' => null,
            'presetClientId' => $request->integer('client') ?: null,
            'options' => InvoicePresenter::editorOptions($current->require()),
        ]);
    }

    public function store(RecurringInvoiceRequest $request, CurrentCompany $current, RecurringInvoices $recurring): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $series = $recurring->save($current->require(), null, $request->fields(), $request->lines(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "“{$series->name}” set up; the first invoice goes out on ".$series->next_issue_on->format('j M Y')]);

        return to_route('invoices.index', ['tab' => 'recurring']);
    }

    public function edit(Request $request, RecurringInvoice $recurring, CurrentCompany $current): Response
    {
        $this->authorizeManage($request);
        $recurring->load('lines');

        return Inertia::render('invoices/editor', [
            'kind' => 'recurring',
            'document' => InvoicePresenter::document($recurring),
            'presetClientId' => null,
            'options' => InvoicePresenter::editorOptions($current->require()),
        ]);
    }

    public function update(RecurringInvoiceRequest $request, RecurringInvoice $recurring, CurrentCompany $current, RecurringInvoices $service): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $service->save($current->require(), $recurring, $request->fields(), $request->lines(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "“{$recurring->name}” saved"]);

        return to_route('invoices.index', ['tab' => 'recurring']);
    }

    public function toggle(Request $request, RecurringInvoice $recurring): RedirectResponse
    {
        $this->authorizeManage($request);
        $recurring->update(['active' => ! $recurring->active]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $recurring->active ? "“{$recurring->name}” resumed" : "“{$recurring->name}” paused"]);

        return back();
    }

    public function destroy(Request $request, RecurringInvoice $recurring, RecurringInvoices $service): RedirectResponse
    {
        $this->authorizeManage($request);
        $service->delete($recurring);
        Inertia::flash('toast', ['type' => 'success', 'message' => "“{$recurring->name}” deleted; invoices already issued stay"]);

        return back();
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->can('action.invoices.manage'), 403);
    }
}
