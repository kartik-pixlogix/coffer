<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Inertia\Testing\AssertableInertia as Assert;

// A page prop called `can` would replace the shared `can` the nav rail reads, and the
// layout would crash in the browser while prop assertions still pass.
test('pages keep the shared permission props', function (string $route) {
    $books = singleBooks();

    $this->actingAs(userWithRole(CompanyRole::Admin, $books->company))
        ->get(route($route))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('can.pages')->has('can.actions'));
})->with(['vault.index', 'vault.requests', 'vault.health', 'vault.audit', 'vault.policies', 'partners.index', 'team.index', 'timesheets.index', 'timesheets.import', 'settings.projects', 'settings.categories', 'income.index', 'expenses.index', 'capital-accounts.index', 'partner-loans.index', 'dashboard', 'reports.index', 'reports.trial-balance', 'reports.balance-sheet', 'settings.company', 'notifications.index', 'settings.notifications', 'billing.index']);

// Every company page, so a new page can't slip past the list above (Phases 12–17 did once).
test('every company page keeps the shared permission props', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);
    $this->actingAs($books->admin);
    $checked = 0;

    $pages = collect(Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
        ->filter(fn (Route $r) => in_array('GET', $r->methods(), true) && in_array('company', $r->gatherMiddleware(), true) && $r->getName() !== null)
        ->filter(fn (Route $r) => preg_match('/export|pdf|download|statement|receipt|logo|year-end|search|exchange-rates|\{(?!invoice\}|moneyAccount\})/', $r->uri()) !== 1);

    foreach ($pages as $route) {
        $uri = str_replace(['{invoice}', '{moneyAccount}'], [(string) $invoice->id, (string) $books->account->id], $route->uri());
        $response = $this->get('/'.ltrim($uri, '/'));

        if (! $response->baseResponse instanceof Response || $response->status() !== 200 || $response->viewData('page') === null) {
            continue;
        }

        $props = $response->viewData('page')['props'];
        expect($props['can']['pages'] ?? null)->not->toBeNull("{$route->getName()} replaced the shared can prop");
        $checked++;
    }

    expect($checked)->toBeGreaterThan(40);
});

test('Settlements in a joint venture keeps the shared permission props (it is JV-only, P12)', function () {
    $books = jvBooks();

    $this->actingAs(userWithRole(CompanyRole::Admin, $books->company))
        ->get(route('settlements.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('can.pages')->has('can.actions'));
});
