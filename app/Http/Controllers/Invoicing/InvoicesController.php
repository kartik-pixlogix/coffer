<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invoicing\InvoiceRequest;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Services\Invoicing\InvoiceMailer;
use App\Services\Invoicing\InvoicePdf;
use App\Services\Invoicing\InvoicePresenter;
use App\Services\Invoicing\Invoices;
use App\Services\Invoicing\RazorpayLinks;
use App\Services\Tax\TaxOptions;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Invoices (D166): the list with quotes and recurring invoices as tabs, the editor for drafts,
 * the invoice page with its payments, credit notes and write-offs, and issue, send, PDF and
 * payment link. No design board covers invoicing (v2); it uses the Income and Statements look.
 */
final class InvoicesController extends Controller
{
    private const int PER_PAGE = 25;

    private const array FILTERS = ['all', 'draft', 'unpaid', 'overdue', 'paid'];

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $today = CarbonImmutable::today();
        $tab = in_array($request->query('tab'), ['quotes', 'recurring'], true) ? (string) $request->query('tab') : 'invoices';
        $filter = in_array($request->query('status'), self::FILTERS, true) ? (string) $request->query('status') : 'all';
        $search = trim((string) $request->query('q', ''));
        // What is still on the receivable, in rupees (D173).
        $owed = 'payable_paise - settled_paise';

        $issued = Invoice::query()->where('status', InvoiceStatus::Issued->value);
        $kpis = [
            'outstandingPaise' => (int) (clone $issued)->sum(DB::raw($owed)),
            'overduePaise' => (int) (clone $issued)->whereDate('due_date', '<', $today->toDateString())->whereRaw("{$owed} > 0")->sum(DB::raw($owed)),
            'overdueCount' => (clone $issued)->whereDate('due_date', '<', $today->toDateString())->whereRaw("{$owed} > 0")->count(),
            'invoicedThisMonthPaise' => (int) (clone $issued)->whereBetween('issue_date', [$today->startOfMonth()->toDateString(), $today->toDateString()])->sum('total_paise'),
            'drafts' => Invoice::query()->where('status', InvoiceStatus::Draft->value)->count(),
        ];

        $invoices = $this->matching(Invoice::query(), $search)
            ->with('client:id,name')
            ->when($filter === 'draft', fn ($q) => $q->where('status', InvoiceStatus::Draft->value))
            ->when($filter === 'unpaid', fn ($q) => $q->where('status', InvoiceStatus::Issued->value)->whereRaw("{$owed} > 0"))
            ->when($filter === 'overdue', fn ($q) => $q->where('status', InvoiceStatus::Issued->value)->whereRaw("{$owed} > 0")->whereDate('due_date', '<', $today->toDateString()))
            ->when($filter === 'paid', fn ($q) => $q->where('status', InvoiceStatus::Issued->value)->whereRaw("{$owed} <= 0"))
            ->orderByDesc('issue_date')->orderByDesc('id')
            ->paginate(self::PER_PAGE, pageName: 'page')->withQueryString()
            ->through(fn (Invoice $i) => InvoicePresenter::invoiceRow($i, $today));

        return Inertia::render('invoices/index', [
            'tab' => $tab,
            'filter' => $filter,
            'search' => $search,
            'kpis' => $kpis,
            'invoices' => $invoices,
            'quotes' => $tab === 'quotes' ? $this->matching(Quote::query(), $search)->with('client:id,name')->orderByDesc('issue_date')->orderByDesc('id')->limit(200)->get()
                ->map(fn (Quote $q) => InvoicePresenter::quoteRow($q, $today))->values() : [],
            'recurring' => $tab === 'recurring' ? RecurringInvoice::query()->with('client:id,name')->orderByDesc('active')->orderBy('next_issue_on')->get()
                ->map(fn (RecurringInvoice $r) => InvoicePresenter::recurringRow($r))->values() : [],
            'counts' => [
                'quotes' => Quote::query()->count(),
                'recurring' => RecurringInvoice::query()->where('active', true)->count(),
                'clients' => Client::query()->whereNull('archived_at')->count(),
            ],
            'abilities' => ['manage' => $user->can('action.invoices.manage')],
        ]);
    }

    public function create(Request $request, CurrentCompany $current): Response
    {
        $this->authorizeManage($request);
        $company = $current->require();
        $client = $request->integer('client') ?: null;

        return Inertia::render('invoices/editor', [
            'kind' => 'invoice',
            'document' => null,
            'presetClientId' => $client,
            'options' => InvoicePresenter::editorOptions($company),
        ]);
    }

    public function store(InvoiceRequest $request, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $company = $current->require();
        // Saving and issuing together: a failed issue leaves no stray draft behind.
        $invoice = DB::transaction(function () use ($request, $company, $invoices, $user): Invoice {
            $draft = $invoices->saveDraft($company, null, $request->fields(), $request->lines(), $user);

            return $request->boolean('issue') ? $invoices->issue($company, $draft, $user) : $draft;
        });

        if (! $invoice->isDraft()) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "Invoice {$invoice->number} issued"]);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Draft saved']);
        }

        return to_route('invoices.show', $invoice);
    }

    public function show(Request $request, Invoice $invoice, CurrentCompany $current): Response
    {
        /** @var User $user */
        $user = $request->user();
        $company = $current->require();
        $invoice->load(['client', 'category', 'project', 'broughtInBy', 'lines', 'payments.moneyAccount', 'payments.voucherEntry:id,voucher_no', 'creditNotes', 'writeOffs.voucherEntry:id,voucher_no']);

        return Inertia::render('invoices/show', [
            'invoice' => InvoicePresenter::invoiceDetail($company, $invoice, CarbonImmutable::today()),
            'tax' => TaxOptions::for($company),
            'today' => CarbonImmutable::today()->toDateString(),
            'abilities' => ['manage' => $user->can('action.invoices.manage'), 'adjust' => $user->can('action.invoices.adjust')],
        ]);
    }

    public function edit(Request $request, Invoice $invoice, CurrentCompany $current): Response|RedirectResponse
    {
        $this->authorizeManage($request);

        if (! $invoice->isDraft()) {
            return to_route('invoices.show', $invoice);
        }

        $invoice->load('lines');

        return Inertia::render('invoices/editor', [
            'kind' => 'invoice',
            'document' => InvoicePresenter::document($invoice),
            'presetClientId' => null,
            'options' => InvoicePresenter::editorOptions($current->require()),
        ]);
    }

    public function update(InvoiceRequest $request, Invoice $invoice, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $company = $current->require();
        $invoice = DB::transaction(function () use ($request, $company, $invoice, $invoices, $user): Invoice {
            $draft = $invoices->saveDraft($company, $invoice, $request->fields(), $request->lines(), $user);

            return $request->boolean('issue') ? $invoices->issue($company, $draft, $user) : $draft;
        });

        if (! $invoice->isDraft()) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "Invoice {$invoice->number} issued"]);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Draft saved']);
        }

        return to_route('invoices.show', $invoice);
    }

    public function destroy(Request $request, Invoice $invoice, Invoices $invoices): RedirectResponse
    {
        $this->authorizeManage($request);
        $invoices->deleteDraft($invoice);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Draft deleted']);

        return to_route('invoices.index');
    }

    public function issue(Request $request, Invoice $invoice, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        $this->authorizeManage($request);
        /** @var User $user */
        $user = $request->user();
        $invoice = $invoices->issue($current->require(), $invoice, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Invoice {$invoice->number} issued"]);

        return back();
    }

    public function duplicate(Request $request, Invoice $invoice, CurrentCompany $current, Invoices $invoices): RedirectResponse
    {
        $this->authorizeManage($request);
        /** @var User $user */
        $user = $request->user();
        $copy = $invoices->duplicate($current->require(), $invoice->load('client'), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Copied to a new draft']);

        return to_route('invoices.edit', $copy);
    }

    public function pdf(Invoice $invoice, CurrentCompany $current, InvoicePdf $pdf): \Symfony\Component\HttpFoundation\Response
    {
        $body = $pdf->render($current->require(), $invoice->load(['client', 'lines']));

        return response($body, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.InvoicePdf::filename($invoice).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function send(Request $request, Invoice $invoice, CurrentCompany $current, InvoiceMailer $mailer): RedirectResponse
    {
        $this->authorizeManage($request);
        $mailer->sendInvoice($current->require(), $invoice->load('client'));
        Inertia::flash('toast', ['type' => 'success', 'message' => "Invoice {$invoice->number} emailed to {$invoice->client->email}"]);

        return back();
    }

    public function paymentLink(Request $request, Invoice $invoice, CurrentCompany $current, RazorpayLinks $links): RedirectResponse
    {
        $this->authorizeManage($request);
        $links->create($current->require(), $invoice->load('client'));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payment link ready']);

        return back();
    }

    /**
     * Invoices or quotes whose number or client name contains the search.
     *
     * @template TModel of Invoice|Quote
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function matching(Builder $query, string $search): Builder
    {
        return $query->when($search !== '', fn (Builder $w) => $w->where(fn (Builder $s) => $s
            ->where('number', 'like', '%'.addcslashes($search, '%_').'%')
            ->orWhereIn('client_id', Client::query()->where('name', 'like', '%'.addcslashes($search, '%_').'%')->select('id'))));
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->can('action.invoices.manage'), 403);
    }
}
