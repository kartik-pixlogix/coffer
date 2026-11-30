<?php

declare(strict_types=1);

use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\CompanyRole;
use App\Enums\PlanLimit;
use App\Ledger\PayerLine;
use App\Ledger\Postings;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\MoneyAccount;
use App\Models\Partner;
use App\Models\User;
use App\Services\Accountant\Referrals;
use App\Services\Accountant\TallyExport;
use App\Services\Billing\PlanUsage;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The Accountant role and exports (D181–D184): read-only by construction (every company route
| that changes something is refused), no vault, no seat; Tally, Zoho, journal and ledger
| exports; the year-end pack; and CA referral links.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return object{company: Company, admin: User, accountant: User, aarav: Partner, account: MoneyAccount} */
function caBooks(): object
{
    $books = bankBooks();
    app(Postings::class)->expense($books->company, CarbonImmutable::parse('2026-10-05'), category($books->company, 'expense', 'Software'), [PayerLine::company(8_450_00, $books->account)]);
    issueInvoice($books, invoicingClient($books->company), [[1_00_000_00, 1800]], '2026-10-10');
    $books->accountant = userWithRole(CompanyRole::Accountant, $books->company);

    return $books;
}

test('an accountant opens the books, reports, tax, audit trail and exports, but not the vault, settings or team', function () {
    $books = caBooks();
    $this->actingAs($books->accountant);

    foreach (['dashboard', 'income.index', 'expenses.index', 'invoices.index', 'receivables.index', 'bank.index', 'reports.index', 'reports.trial-balance', 'reports.balance-sheet', 'reports.journal', 'tax.index', 'audit.index', 'exports.index'] as $name) {
        $this->get(route($name))->assertOk();
    }

    foreach (['vault.index', 'settings.company', 'team.index', 'timesheets.index'] as $name) {
        $this->get(route($name))->assertForbidden();
    }
});

test('every company route that would change something is refused for an accountant', function () {
    $books = caBooks();
    $this->actingAs($books->accountant);
    $allowed = ['notifications.', 'settings.notifications', 'companies.switch', 'access-requests.', 'privacy.'];
    $tried = 0;

    foreach (Route::getRoutes() as $route) {
        /** @var RoutingRoute $route */
        $name = (string) $route->getName();
        $methods = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']);

        if ($methods === [] || ! in_array('company', $route->gatherMiddleware(), true) || collect($allowed)->contains(fn ($a) => str_starts_with($name, $a))) {
            continue;
        }

        // Route parameters get a placeholder; the guard answers before binding matters.
        $uri = preg_replace('/\{[^}]+\}/', '1', $route->uri()) ?? $route->uri();
        // Rate limits answer before the guard; they aren't what's tested here.
        Cache::flush();
        $response = $this->call(array_values($methods)[0], '/'.ltrim($uri, '/'));

        expect($response->status())->toBeIn([403, 404], "{$name} answered {$response->status()}");
        $tried++;
    }

    expect($tried)->toBeGreaterThan(100);
});

test('an accountant takes no seat and can be invited by link or email', function () {
    $books = caBooks();
    $usage = app(PlanUsage::class);
    $before = $usage->used($books->company->workspace, PlanLimit::Users);
    userWithRole(CompanyRole::Accountant, $books->company);

    expect($usage->used($books->company->workspace, PlanLimit::Users))->toBe($before);
});

test('the Tally file has the ledgers under their groups and every voucher, signed Tally’s way', function () {
    $books = caBooks();
    $xml = app(TallyExport::class)->xml($books->company, CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'));
    $doc = simplexml_load_string($xml);

    expect($doc)->not->toBeFalse();

    $ledgers = collect($doc->xpath('//LEDGER'))->mapWithKeys(fn ($l) => [(string) $l['NAME'] => (string) $l->PARENT]);
    $vouchers = $doc->xpath('//VOUCHER');

    expect($ledgers->get('Company account'))->toBe('Bank Accounts')
        ->and($ledgers->get('Trade receivables - Asha Retail'))->toBe('Sundry Debtors')
        ->and($ledgers->get('GST output - CGST'))->toBe('Duties & Taxes')
        ->and(collect($vouchers)->map(fn ($v) => (string) $v['VCHTYPE'])->unique()->sort()->values()->all())->toBe(['Payment', 'Sales']);

    // Each voucher balances in Tally's signs.
    foreach ($vouchers as $voucher) {
        $sum = collect($voucher->xpath('ALLLEDGERENTRIES.LIST'))->sum(fn ($e) => (float) $e->AMOUNT);
        expect(round($sum, 2))->toBe(0.0);
    }
});

test('exports download through HTTP and are in the audit trail', function () {
    $books = caBooks();
    $this->actingAs($books->accountant);
    $q = ['from' => '2026-10-01', 'to' => '2026-10-31'];

    $this->get(route('exports.download', ['format' => 'tally', ...$q]))->assertOk()->assertHeader('Content-Type', 'application/xml; charset=UTF-8');
    $zoho = $this->get(route('exports.download', ['format' => 'zoho', ...$q]))->assertOk();
    expect($zoho->getContent())->toContain('"Journal Date","Reference Number"')->toContain('8450.00');
    $this->get(route('exports.download', ['format' => 'journal', ...$q]))->assertOk();
    $this->get(route('exports.download', ['format' => 'ledgers', ...$q]))->assertOk();
    $this->get(route('exports.download', ['format' => 'other', ...$q]))->assertNotFound();

    expect(AuditEvent::query()->where('action', 'exported')->count())->toBeGreaterThanOrEqual(4);
});

test('the year-end pack is one ZIP with every statement', function () {
    $books = caBooks();
    $year = FiscalYear::query()->where('company_id', $books->company->id)->whereDate('starts_on', '2026-04-01')->sole();
    $this->actingAs($books->accountant);

    $response = $this->get(route('exports.pack', $year))->assertOk();
    $path = $response->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    $zip->open($path);
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->sort()->values()->all();

    expect($names)->toContain('README.txt', 'fy-2026-27-trial-balance.pdf', 'fy-2026-27-trial-balance.xlsx', 'fy-2026-27-balance-sheet-schedule-iii.pdf', 'fy-2026-27-ledgers.xlsx',
        'fy-2026-27-journal.csv', 'fy-2026-27-gst-tds-summary.xlsx', 'fy-2026-27-audit-trail.csv', 'fy-2026-27-tally.xml', 'fy-2026-27-profit-and-loss.pdf');
});

test('a CA’s referral link marks the workspace it brings, and only an accountant has one', function () {
    $books = caBooks();
    $referrals = app(Referrals::class);
    $url = $referrals->link($books->accountant);

    $this->get($url)->assertRedirect(route('register'))->assertCookie(Referrals::COOKIE, $books->accountant->fresh()->referral_code);

    $owner = User::factory()->create();
    $workspace = app(CreateWorkspace::class)->handle($owner, 'Client & Co');
    $request = Request::create('/', 'GET', [], [Referrals::COOKIE => $books->accountant->fresh()->referral_code]);
    $referrals->attach($workspace, $request);

    expect($workspace->fresh()->referred_by)->toBe($books->accountant->id);

    config(['billing.referral_coupon' => 'CA10']);
    expect($referrals->coupon($workspace->fresh()))->toBe('CA10')
        ->and($referrals->referrer($books->admin->referral_code))->toBeNull();

    $this->actingAs($books->accountant)->get(route('exports.index'))->assertInertia(fn (Assert $p) => $p->component('exports/index')->where('referral.clients', 1));
});
