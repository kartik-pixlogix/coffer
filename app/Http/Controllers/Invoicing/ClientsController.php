<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Actions\Invoicing\SaveClient;
use App\Http\Controllers\Controller;
use App\Http\Requests\Invoicing\ClientRequest;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\RecurringInvoice;
use App\Models\User;
use App\Services\Invoicing\InvoicePresenter;
use App\Services\Tax\GstStates;
use App\Support\CurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Clients (D165): the people and businesses the company invoices, with what each owes. A
 * client with invoices is archived rather than deleted, so its invoices keep their party.
 */
final class ClientsController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $archived = $request->boolean('archived');

        $outstanding = Invoice::query()->where('status', 'issued')
            ->groupBy('client_id')
            ->selectRaw('client_id, SUM(total_paise - received_paise - tds_paise - credited_paise - written_off_paise) as owed')
            ->pluck('owed', 'client_id');

        $clients = Client::query()
            ->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('name')->get()
            ->map(fn (Client $c) => InvoicePresenter::clientRow($c, (int) ($outstanding[$c->id] ?? 0)))->values();

        return Inertia::render('clients/index', [
            'clients' => $clients,
            'archived' => $archived,
            'archivedCount' => Client::query()->whereNotNull('archived_at')->count(),
            'states' => GstStates::options(),
            'can' => ['manage' => $user->can('action.invoices.manage')],
        ]);
    }

    public function store(ClientRequest $request, CurrentCompany $current, SaveClient $save): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $client = $save->save($current->require(), null, $request->fields(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$client->name} added"]);
        Inertia::flash('created', ['id' => $client->id, 'name' => $client->name]);

        return back();
    }

    public function update(ClientRequest $request, Client $client, CurrentCompany $current, SaveClient $save): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $save->save($current->require(), $client, $request->fields(), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$client->name} saved"]);

        return back();
    }

    /** Archive (or restore) a client; one with no invoices or quotes can be deleted outright. */
    public function destroy(Request $request, Client $client): RedirectResponse
    {
        abort_unless($request->user()?->can('action.invoices.manage'), 403);

        $used = Invoice::query()->withTrashed()->where('client_id', $client->id)->exists()
            || Quote::query()->withTrashed()->where('client_id', $client->id)->exists()
            || RecurringInvoice::query()->withTrashed()->where('client_id', $client->id)->exists();

        if ($request->boolean('restore')) {
            $client->update(['archived_at' => null]);
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$client->name} restored"]);
        } elseif ($used) {
            $client->update(['archived_at' => now()]);
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$client->name} archived; their invoices stay"]);
        } else {
            $client->delete();
            Inertia::flash('toast', ['type' => 'success', 'message' => "{$client->name} deleted"]);
        }

        return back();
    }
}
