<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Enums\PaymentMethod;
use App\Models\CompanyLut;
use App\Models\ExchangeRate;
use App\Models\FxConversion;
use App\Models\GstRefund;
use App\Models\Invoice;
use App\Models\MoneyAccount;
use App\Services\Invoicing\Invoices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Multi-currency pages and routes (D171–D175): Settings › Money accounts, LUTs, IGST refunds, the
| ECB rate, and a USD invoice from the editor to its receipt, through HTTP, with who may do what.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('Settings › Money accounts lists accounts with foreign balances; only Admins open it', function () {
    $books = invoicingBooks();
    $usd = usdAccount($books);

    $this->actingAs($books->admin)->get(route('settings.money-accounts'))->assertInertia(fn (Assert $p) => $p->component('settings/money-accounts')
        ->where('accounts.1.currency', 'USD')->where('accounts.1.foreignMinor', 0)->where('accounts.1.id', $usd->id));

    foreach ([CompanyRole::Partner, CompanyRole::Member, CompanyRole::Viewer] as $role) {
        $this->actingAs(userWithRole($role, $books->company))->get(route('settings.money-accounts'))->assertForbidden();
    }
});

test('an account can be added, renamed and archived; its currency is fixed once it has entries', function () {
    $books = invoicingBooks();
    $this->actingAs($books->admin);

    $this->post(route('settings.money-accounts.store'), ['name' => 'ICICI EEFC', 'kind' => 'bank', 'currency' => 'USD', 'bank_label' => 'ICICI ·· 9911'])->assertRedirect();
    $account = MoneyAccount::query()->where('name', 'ICICI EEFC')->sole();
    expect($account->currency->value)->toBe('USD')->and($account->bank_label)->toBe('ICICI ·· 9911');

    $this->post(route('settings.money-accounts.store'), ['name' => 'ICICI EEFC', 'kind' => 'bank', 'currency' => 'USD'])->assertSessionHasErrors('name');

    $this->put(route('settings.money-accounts.update', $account), ['name' => 'ICICI USD', 'kind' => 'bank', 'currency' => 'EUR'])->assertRedirect();
    expect($account->fresh()->name)->toBe('ICICI USD')->and($account->fresh()->currency->value)->toBe('EUR');

    // With money in it, the currency stays and it can't be archived.
    $account->refresh()->update(['currency' => 'USD']);
    $invoice = issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000);
    app(Invoices::class)->receive($books->company, $invoice, CarbonImmutable::parse('2026-11-01'), 83_000_00, 0, null, $account->fresh(), PaymentMethod::Bank, null, $books->admin, foreignMinor: 1_000_00);

    $this->put(route('settings.money-accounts.update', $account), ['name' => 'ICICI USD', 'kind' => 'bank', 'currency' => 'GBP'])->assertSessionHasErrors('currency');
    $this->patch(route('settings.money-accounts.archive', $account))->assertSessionHasErrors('account');
    $this->patch(route('settings.money-accounts.archive', $books->account))->assertSessionHasErrors('account');
});

test('a conversion through HTTP posts the gain, and can be deleted', function () {
    $books = invoicingBooks();
    $usd = usdAccount($books);
    $invoice = issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000);
    app(Invoices::class)->receive($books->company, $invoice, CarbonImmutable::parse('2026-11-01'), 83_000_00, 0, null, $usd, PaymentMethod::Bank, null, $books->admin, foreignMinor: 1_000_00);
    $this->actingAs($books->admin);

    $this->post(route('settings.money-accounts.convert'), [
        'from_account_id' => $usd->id, 'to_account_id' => $books->account->id, 'converted_on' => '2026-11-10',
        'foreign_minor' => 1_000_00, 'amount_paise' => 84_000_00, 'reference' => 'Deal 1',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $conversion = FxConversion::query()->sole();
    expect($conversion->fx_paise)->toBe(1_000_00);

    $this->post(route('settings.money-accounts.convert'), [
        'from_account_id' => $books->account->id, 'to_account_id' => $usd->id, 'converted_on' => '2026-11-10', 'foreign_minor' => 100, 'amount_paise' => 100,
    ])->assertSessionHasErrors('from_account_id');

    $this->delete(route('settings.money-accounts.conversions.destroy', $conversion))->assertRedirect();
    expect(FxConversion::query()->count())->toBe(0);
});

test('LUTs are added and removed in Settings › Tax; an overlapping one is refused', function () {
    $books = invoicingBooks();
    $this->actingAs($books->admin);

    $this->post(route('settings.tax.luts.store'), ['arn' => 'ad2704260001234', 'filed_on' => '2026-03-20', 'valid_from' => '2026-04-01', 'valid_to' => '2027-03-31'])->assertRedirect()->assertSessionHasNoErrors();
    $lut = CompanyLut::query()->sole();
    expect($lut->arn)->toBe('AD2704260001234');

    $this->post(route('settings.tax.luts.store'), ['arn' => 'AD2704260009999', 'filed_on' => '2026-03-20', 'valid_from' => '2026-10-01', 'valid_to' => '2027-09-30'])->assertSessionHasErrors('valid_from');
    $this->get(route('settings.tax'))->assertInertia(fn (Assert $p) => $p->component('settings/tax')->where('luts.0.arn', 'AD2704260001234')->where('luts.0.current', true));

    // Once an invoice is issued under it, it stays.
    issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000);
    $this->delete(route('settings.tax.luts.destroy', $lut))->assertSessionHasErrors('lut');

    $this->actingAs(userWithRole(CompanyRole::Partner, $books->company))->post(route('settings.tax.luts.store'), ['arn' => 'X', 'filed_on' => '2026-03-20', 'valid_from' => '2027-04-01', 'valid_to' => '2028-03-31'])->assertForbidden();
});

test('an IGST refund is recorded and deleted from the Tax page by those who manage tax', function () {
    $books = invoicingBooks();
    issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000);
    $this->actingAs($books->admin);

    $this->get(route('tax.index', ['month' => '2026-10']))->assertInertia(fn (Assert $p) => $p->component('tax/index')
        ->where('refunds.due', 14_940_00)->where('gstr1.exports.0.type', 'WPAY'));

    $this->post(route('tax.gst-refunds.store'), ['received_on' => '2026-11-12', 'amount_paise' => 14_940_00, 'money_account_id' => $books->account->id, 'reference' => 'RFD-06'])
        ->assertRedirect()->assertSessionHasNoErrors();
    $refund = GstRefund::query()->sole();

    $this->post(route('tax.gst-refunds.store'), ['received_on' => '2026-11-12', 'amount_paise' => 100, 'money_account_id' => $books->account->id])->assertSessionHasErrors('amount_paise');
    $this->delete(route('tax.gst-refunds.destroy', $refund))->assertRedirect();

    $this->actingAs(userWithRole(CompanyRole::Partner, $books->company))
        ->post(route('tax.gst-refunds.store'), ['received_on' => '2026-11-12', 'amount_paise' => 100, 'money_account_id' => $books->account->id])->assertForbidden();
});

test('the ECB rate comes back for the editor; nothing but the currency and date is sent', function () {
    $books = invoicingBooks();
    Http::fake(['api.frankfurter.dev/*' => Http::response(['amount' => 1.0, 'base' => 'USD', 'date' => '2026-11-13', 'rates' => ['INR' => 84.1234]])]);
    $this->actingAs($books->admin);

    $this->getJson(route('exchange-rates.show', ['currency' => 'USD', 'date' => '2026-11-15']))->assertOk()->assertJson(['rate' => '84.1234', 'date' => '2026-11-13']);

    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.frankfurter.dev/v1/2026-11-15') && str_contains($request->url(), 'base=USD'));
    expect(ExchangeRate::query()->sole()->rate_micro)->toBe(84_123_400);

    $this->getJson(route('exchange-rates.show', ['currency' => 'XYZ', 'date' => '2026-11-15']))->assertUnprocessable();
    $this->actingAs(userWithRole(CompanyRole::Viewer, $books->company))->getJson(route('exchange-rates.show', ['currency' => 'USD', 'date' => '2026-11-15']))->assertForbidden();
});

test('a USD invoice from the editor needs a rate, issues under LUT and takes a dollar receipt', function () {
    $books = invoicingBooks();
    addLut($books);
    $client = usdClient($books);
    $this->actingAs($books->admin);
    $payload = [
        'client_id' => $client->id, 'category_id' => category($books->company, 'income', 'Project')->id, 'brought_in_by' => $books->aarav->id,
        'issue_date' => '2026-11-10', 'due_date' => '2026-12-10', 'issue' => true,
        'lines' => [['description' => 'App build', 'hsn_sac' => '998314', 'unit' => 'NOS', 'quantity' => '2', 'unit_paise' => 1_500_00, 'rate_bps' => 1800]],
    ];

    $this->post(route('invoices.store'), $payload)->assertSessionHasErrors('exchange_rate');
    $this->post(route('invoices.store'), [...$payload, 'exchange_rate' => '83.5'])->assertRedirect()->assertSessionHasNoErrors();

    $invoice = Invoice::query()->sole();
    expect($invoice->currency->value)->toBe('USD')
        ->and($invoice->foreign_total_minor)->toBe(3_000_00)
        ->and($invoice->subtotal_paise)->toBe(2_50_500_00)
        ->and($invoice->export_option)->toBe('lut')
        ->and($invoice->igst_paise)->toBe(0);

    $this->get(route('invoices.show', $invoice))->assertInertia(fn (Assert $p) => $p->where('invoice.currency', 'USD')->where('invoice.foreignBalanceMinor', 3_000_00)->where('invoice.exchangeRate', '83.50'));
    $this->get(route('invoices.pdf', $invoice))->assertOk();

    $this->post(route('invoices.payments.store', $invoice), [
        'received_on' => '2026-11-14', 'amount_paise' => 2_52_000_00, 'foreign_minor' => 3_000_00, 'money_account_id' => $books->account->id, 'method' => 'bank',
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($invoice->fresh()->balance())->toBe(0)->and($invoice->fresh()->payments()->sole()->fx_paise)->toBe(1_500_00);

    $this->post(route('invoices.payment-link', $invoice))->assertSessionHasErrors('payment_link');
});

test('a foreign-currency account is left out of expense pickers and refused by them', function () {
    $books = invoicingBooks();
    $usd = usdAccount($books);
    $this->actingAs($books->admin);

    $this->get(route('expenses.index'))->assertInertia(fn (Assert $p) => $p->where('options.accounts', fn ($accounts) => collect($accounts)->doesntContain('id', $usd->id)));
    $this->post(route('capital-accounts.store'), ['kind' => 'contribution', 'partner_id' => $books->aarav->id, 'amount_paise' => 1_000_00, 'date' => '2026-11-10', 'money_account_id' => $usd->id])
        ->assertSessionHasErrors('money_account_id');
});

test('recurring invoices stay in rupees', function () {
    $books = invoicingBooks();
    $client = usdClient($books);
    $this->actingAs($books->admin);

    $this->post(route('recurring.store'), [
        'client_id' => $client->id, 'category_id' => category($books->company, 'income', 'Project')->id, 'brought_in_by' => $books->aarav->id,
        'name' => 'Retainer', 'frequency' => 'monthly', 'next_issue_on' => '2026-12-01',
        'lines' => [['description' => 'Support', 'quantity' => '1', 'unit_paise' => 1_000_00, 'rate_bps' => 1800]],
    ])->assertSessionHasErrors('client_id');
});
