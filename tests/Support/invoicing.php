<?php

declare(strict_types=1);

use App\Enums\AccountRole;
use App\Enums\ClientKind;
use App\Enums\CompanyRole;
use App\Enums\Currency;
use App\Enums\GstRegistration;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyLut;
use App\Models\Invoice;
use App\Models\MoneyAccount;
use App\Models\Partner;
use App\Services\Invoicing\BillingMath;
use App\Services\Invoicing\Invoices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Invoicing fixtures (Phase 13): a regular-registered Maharashtra company, clients, and issued invoices.
*/

function invoicingClient(Company $company, ClientKind $kind = ClientKind::Registered, ?string $gstin = '27AABCA9999Z1Z5', string $name = 'Asha Retail', ?string $state = null): Client
{
    return Client::query()->create([
        'company_id' => $company->id, 'name' => $name, 'kind' => $kind, 'gstin' => $kind === ClientKind::Registered ? $gstin : null,
        'state_code' => $kind === ClientKind::Registered ? substr((string) $gstin, 0, 2) : $state, 'country' => $kind === ClientKind::Foreign ? 'USA' : 'India',
        'billing_address' => '12 MG Road, Pune', 'email' => 'accounts@'.strtolower(str_replace(' ', '', $name)).'.test',
    ]);
}

/** @return object{company: Company, admin: User, aarav: Partner, account: MoneyAccount} */
function invoicingBooks(bool $jv = false): object
{
    $books = $jv ? jvBooks() : singleBooks();
    $books->company->update(['gst_registration' => GstRegistration::Regular, 'state_code' => '27', 'gstin' => '27AAJCV1234K1Z8', 'address' => '4th floor, Baner, Pune']);
    $books->admin = userWithRole(CompanyRole::Admin, $books->company);

    return $books;
}

/** Draft and issue an invoice: one line per [taxable, rate bps]. */
function issueInvoice(object $books, Client $client, array $lines, string $date = '2026-10-10', int $terms = 15): Invoice
{
    $company = $books->company->fresh();
    $supply = BillingMath::supply($company, $client);
    $priced = BillingMath::lines($company, $supply, array_map(fn (array $l) => ['description' => 'Design sprint', 'hsn_sac' => '998314', 'quantity' => '1', 'unit_paise' => $l[0], 'rate_bps' => $l[1]], $lines));
    $invoices = app(Invoices::class);
    $draft = $invoices->saveDraft($company, null, [
        'client_id' => $client->id, 'supply' => $supply->value, 'place_of_supply' => BillingMath::placeOfSupply($company, $client),
        'category_id' => category($company, 'income', 'Project')->id, 'brought_in_by' => $books->aarav->id,
        'issue_date' => $date, 'due_date' => CarbonImmutable::parse($date)->addDays($terms)->toDateString(), ...BillingMath::totals($priced),
    ], $priced, $books->admin);

    return $invoices->issue($company, $draft, $books->admin);
}

/*
| Multi-currency fixtures (Phase 14, D171–D175).
*/

function usdClient(object $books, string $name = 'Acme Inc'): Client
{
    $client = invoicingClient($books->company, ClientKind::Foreign, name: $name);
    $client->update(['currency' => Currency::USD]);

    return $client;
}

function addLut(object $books, string $from = '2026-04-01', string $to = '2027-03-31'): CompanyLut
{
    return CompanyLut::query()->create(['company_id' => $books->company->id, 'arn' => 'AD270426000123X', 'filed_on' => '2026-03-20', 'valid_from' => $from, 'valid_to' => $to]);
}

function usdAccount(object $books, ?int $sideId = null): MoneyAccount
{
    return MoneyAccount::query()->create(['company_id' => $books->company->id, 'name' => 'HDFC EEFC USD', 'kind' => 'bank', 'currency' => 'USD', 'side_id' => $sideId, 'position' => 9]);
}

/** Draft and issue an invoice in the client's currency: one line per [price in cents, rate bps], at `$rate` (millionths). */
function issueForeignInvoice(object $books, Client $client, array $lines, int $rate, string $date = '2026-10-10', ?string $exportOption = null): Invoice
{
    $company = $books->company->fresh();
    $supply = BillingMath::supply($company, $client);
    $igst = $exportOption === 'igst' || ($exportOption === null && CompanyLut::inForce($company, CarbonImmutable::parse($date)) === null);
    $priced = BillingMath::lines($company, $supply, array_map(fn (array $l) => ['description' => 'Design sprint', 'hsn_sac' => '998314', 'quantity' => '1', 'unit_paise' => $l[0], 'rate_bps' => $l[1]], $lines), $rate, $igst);
    $invoices = app(Invoices::class);
    $draft = $invoices->saveDraft($company, null, [
        'client_id' => $client->id, 'supply' => $supply->value, 'place_of_supply' => BillingMath::placeOfSupply($company, $client),
        'currency' => $client->currency->value, 'exchange_rate_micro' => $rate, 'export_option' => $exportOption, 'foreign_total_minor' => BillingMath::foreignTotal($priced),
        'category_id' => category($company, 'income', 'Project')->id, 'brought_in_by' => $books->aarav->id,
        'issue_date' => $date, 'due_date' => CarbonImmutable::parse($date)->addDays(30)->toDateString(), ...BillingMath::totals($priced),
    ], $priced, $books->admin);

    return $invoices->issue($company, $draft, $books->admin);
}

/** Debits − credits on a role's accounts as on a date. */
function roleBalance(Company $company, AccountRole $role, string $asOf = '2026-11-15'): int
{
    return (int) DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
        ->where('l.company_id', $company->id)->where('a.role', $role->value)->where('l.date', '<=', $asOf)
        ->selectRaw('COALESCE(SUM(l.debit_paise - l.credit_paise), 0) as b')->value('b');
}
