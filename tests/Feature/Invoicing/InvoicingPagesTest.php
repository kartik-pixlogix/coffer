<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Mail\InvoiceMail;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\InvoiceSettings;
use App\Models\Quote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The invoicing pages and routes (D165–D170): who can open and change what, validation, and the
| happy paths through HTTP.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return array<string, mixed> */
function invoicePayload(object $books, Client $client, array $overrides = []): array
{
    return [
        'client_id' => $client->id,
        'category_id' => category($books->company, 'income', 'Project')->id,
        'brought_in_by' => $books->aarav->id,
        'issue_date' => '2026-11-10',
        'due_date' => '2026-11-25',
        'lines' => [['description' => 'Website build', 'hsn_sac' => '998314', 'unit' => 'NOS', 'quantity' => '2', 'unit_paise' => 50_000_00, 'rate_bps' => 1800]],
        ...$overrides,
    ];
}

test('every invoicing page opens for an Admin', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $invoice = issueInvoice($books, $client, [[10_000_00, 1800]]);
    $quote = Quote::query()->create(['company_id' => $books->company->id, 'client_id' => $client->id, 'number' => 'QT/2026-27/0001', 'status' => 'draft', 'issue_date' => '2026-11-01', 'supply' => 'intra', 'place_of_supply' => '27']);
    $this->actingAs($books->admin);

    $this->get(route('invoices.index'))->assertInertia(fn (Assert $p) => $p->component('invoices/index')->where('kpis.outstandingPaise', 11_800_00));
    $this->get(route('invoices.index', ['tab' => 'quotes']))->assertInertia(fn (Assert $p) => $p->component('invoices/index')->has('quotes', 1));
    $this->get(route('invoices.index', ['tab' => 'recurring']))->assertInertia(fn (Assert $p) => $p->component('invoices/index'));
    $this->get(route('invoices.create'))->assertInertia(fn (Assert $p) => $p->component('invoices/editor')->where('kind', 'invoice')->has('options.clients', 1));
    $this->get(route('invoices.show', $invoice))->assertInertia(fn (Assert $p) => $p->component('invoices/show')->where('invoice.number', 'INV/2026-27/0001'));
    $this->get(route('invoices.edit', $invoice))->assertRedirect(route('invoices.show', $invoice));
    $this->get(route('quotes.create'))->assertInertia(fn (Assert $p) => $p->component('invoices/editor')->where('kind', 'quote'));
    $this->get(route('quotes.show', $quote))->assertInertia(fn (Assert $p) => $p->component('invoices/quote'));
    $this->get(route('recurring.create'))->assertInertia(fn (Assert $p) => $p->component('invoices/editor')->where('kind', 'recurring'));
    $this->get(route('clients.index'))->assertInertia(fn (Assert $p) => $p->component('clients/index')->where('clients.0.outstandingPaise', 11_800_00));
    $this->get(route('receivables.index'))->assertInertia(fn (Assert $p) => $p->component('receivables/index')->where('aging.total', 11_800_00)->where('aging.ledger', 11_800_00));
    $this->get(route('settings.invoicing'))->assertInertia(fn (Assert $p) => $p->component('settings/invoicing'));
    $this->get(route('invoices.pdf', $invoice))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(route('receivables.export'))->assertOk();
});

test('Partners can invoice but not credit or write off; Members and Viewers see nothing', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $invoice = issueInvoice($books, $client, [[10_000_00, 1800]]);
    $partner = userWithRole(CompanyRole::Partner, $books->company);

    $this->actingAs($partner)->get(route('invoices.index'))->assertOk();
    $this->actingAs($partner)->get(route('receivables.index'))->assertOk();
    $this->actingAs($partner)->post(route('invoices.store'), invoicePayload($books, $client))->assertRedirect();
    $this->actingAs($partner)->post(route('invoices.credit-notes.store', $invoice), ['issued_on' => '2026-11-12', 'reason' => 'x', 'lines' => [$invoice->lines[0]->id => 100]])->assertForbidden();
    $this->actingAs($partner)->post(route('invoices.write-offs.store', $invoice), ['written_off_on' => '2026-11-12', 'reason' => 'x', 'amount_paise' => 100])->assertForbidden();
    $this->actingAs($partner)->get(route('settings.invoicing'))->assertForbidden();

    foreach ([CompanyRole::Member, CompanyRole::Viewer] as $role) {
        $user = userWithRole($role, $books->company);
        $this->actingAs($user)->get(route('invoices.index'))->assertForbidden();
        $this->actingAs($user)->get(route('invoices.show', $invoice))->assertForbidden();
        $this->actingAs($user)->get(route('invoices.pdf', $invoice))->assertForbidden();
        $this->actingAs($user)->get(route('receivables.index'))->assertForbidden();
        $this->actingAs($user)->post(route('clients.store'), ['name' => 'X', 'kind' => 'unregistered', 'state_code' => '27'])->assertForbidden();
    }
});

test('a company’s invoices are invisible from another company', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);
    $other = invoicingBooks();

    $this->actingAs($other->admin)->get(route('invoices.show', $invoice))->assertNotFound();
    $this->actingAs($other->admin)->get(route('invoices.pdf', $invoice))->assertNotFound();
});

test('saving and issuing through HTTP posts the invoice; bad lines are refused', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $this->actingAs($books->admin);

    $this->post(route('invoices.store'), invoicePayload($books, $client, ['lines' => [['description' => '', 'quantity' => '0', 'unit_paise' => -1, 'rate_bps' => 1234]]]))
        ->assertSessionHasErrors(['lines.0.description', 'lines.0.quantity', 'lines.0.unit_paise', 'lines.0.rate_bps']);
    $this->post(route('invoices.store'), invoicePayload($books, $client, ['due_date' => '2026-11-01']))->assertSessionHasErrors('due_date');

    $this->post(route('invoices.store'), invoicePayload($books, $client, ['issue' => true]))->assertSessionHasNoErrors();

    $invoice = Invoice::query()->where('company_id', $books->company->id)->sole();
    expect($invoice->number)->toBe('INV/2026-27/0001')
        ->and($invoice->subtotal_paise)->toBe(1_00_000_00)
        ->and($invoice->total_paise)->toBe(1_18_000_00);
});

test('a failed issue leaves no stray draft', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $client->update(['gstin' => null]);

    $this->actingAs($books->admin)->post(route('invoices.store'), invoicePayload($books, $client, ['issue' => true]))->assertSessionHasErrors('client_id');

    expect(Invoice::query()->where('company_id', $books->company->id)->count())->toBe(0);
});

test('a payment through HTTP is checked against what is owed', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);
    $this->actingAs($books->admin);
    $pay = fn (array $data) => $this->post(route('invoices.payments.store', $invoice), [
        'received_on' => '2026-11-12', 'amount_paise' => 11_800_00, 'money_account_id' => $books->account->id, 'method' => 'bank', ...$data,
    ]);

    $pay(['amount_paise' => 20_000_00])->assertSessionHasErrors('amount_paise');
    $pay(['received_on' => '2026-09-01'])->assertSessionHasErrors('received_on');
    $pay(['tds_paise' => 1_000_00])->assertSessionHasErrors('tds_section');
    $pay(['amount_paise' => 10_800_00, 'tds_paise' => 1_000_00, 'tds_section' => '194J_professional'])->assertSessionHasNoErrors();

    expect($invoice->fresh()->balance())->toBe(0);
});

test('clients are validated: registered needs a GSTIN and address, others a state or country', function () {
    $books = invoicingBooks();
    $this->actingAs($books->admin);

    $this->post(route('clients.store'), ['name' => 'Asha', 'kind' => 'registered'])->assertSessionHasErrors(['gstin', 'billing_address']);
    $this->post(route('clients.store'), ['name' => 'Asha', 'kind' => 'registered', 'gstin' => '99AABCA9999Z1Z5', 'billing_address' => 'Pune'])->assertSessionHasErrors('gstin');
    $this->post(route('clients.store'), ['name' => 'Walk-in', 'kind' => 'unregistered'])->assertSessionHasErrors('state_code');
    $this->post(route('clients.store'), ['name' => 'Acme', 'kind' => 'foreign'])->assertSessionHasErrors('country');
    $this->post(route('clients.store'), ['name' => 'Asha', 'kind' => 'registered', 'gstin' => '27aabca9999z1z5', 'billing_address' => 'Pune', 'cc_emails' => 'a@b.test, nope'])->assertSessionHasErrors('cc_emails');
    $this->post(route('clients.store'), ['name' => 'Asha', 'kind' => 'registered', 'gstin' => '27aabca9999z1z5', 'billing_address' => 'Pune'])->assertSessionHasNoErrors();

    $client = Client::query()->where('company_id', $books->company->id)->sole();
    expect($client->gstin)->toBe('27AABCA9999Z1Z5')->and($client->state_code)->toBe('27');

    // A client with invoices is archived, not deleted.
    issueInvoice($books, $client, [[1_000_00, 1800]]);
    $this->delete(route('clients.destroy', $client))->assertSessionHasNoErrors();
    expect($client->fresh()->archived_at)->not->toBeNull()->and($client->fresh()->trashed())->toBeFalse();
});

test('sending an invoice queues the email with the PDF to the client and CCs', function () {
    Mail::fake();
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $client->update(['cc_emails' => 'cfo@asha.test']);
    $invoice = issueInvoice($books, $client, [[10_000_00, 1800]]);

    $this->actingAs($books->admin)->post(route('invoices.send', $invoice))->assertSessionHasNoErrors();

    Mail::assertQueued(InvoiceMail::class, fn ($m) => $m->hasTo('accounts@asharetail.test') && $m->hasCc('cfo@asha.test') && $m->reminder === null);
    expect($invoice->fresh()->sent_at)->not->toBeNull();
});

test('invoice settings keep secrets write-only and never send them to the page', function () {
    $books = invoicingBooks();
    $this->actingAs($books->admin);

    $this->put(route('settings.invoicing.update'), [
        'payment_terms_days' => 30, 'reminder_days' => '-3, 0, 7', 'reminders_enabled' => true, 'upi_vpa' => 'vertex@hdfcbank',
        'razorpay_key_id' => 'rzp_test_abcdef123', 'razorpay_key_secret' => 'super-secret', 'razorpay_webhook_secret' => 'wh-secret',
    ])->assertSessionHasNoErrors();
    $this->put(route('settings.invoicing.update'), ['payment_terms_days' => 30, 'reminder_days' => '-3,0,7', 'razorpay_key_id' => 'rzp_test_abcdef123'])->assertSessionHasNoErrors();

    $settings = InvoiceSettings::for($books->company);
    expect($settings->razorpay_key_secret)->toBe('super-secret')
        ->and($settings->reminderOffsets())->toBe([-3, 0, 7])
        ->and($settings->webhook_token)->toHaveLength(40);

    $this->get(route('settings.invoicing'))->assertInertia(fn (Assert $p) => $p
        ->where('settings.razorpaySecretSet', true)
        ->missing('settings.razorpayKeySecret')
        ->where('settings.webhookUrl', route('webhooks.razorpay', $settings->webhook_token)));

    $this->put(route('settings.invoicing.update'), ['payment_terms_days' => 30, 'reminder_days' => 'soon'])->assertSessionHasErrors('reminder_days');
});

test('quotes convert to a draft invoice and recurring invoices save through HTTP', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $this->actingAs($books->admin);

    $this->post(route('quotes.store'), [...invoicePayload($books, $client), 'valid_until' => '2026-12-10'])->assertSessionHasNoErrors();
    $quote = Quote::query()->where('company_id', $books->company->id)->sole();
    $this->post(route('quotes.convert', $quote))->assertRedirect();
    expect($quote->fresh()->invoice_id)->not->toBeNull();

    $this->post(route('recurring.store'), [...invoicePayload($books, $client), 'name' => 'Retainer', 'frequency' => 'monthly', 'next_issue_on' => '2026-12-31'])
        ->assertSessionHasErrors('next_issue_on');
    $this->post(route('recurring.store'), [...invoicePayload($books, $client), 'name' => 'Retainer', 'frequency' => 'monthly', 'next_issue_on' => '2026-12-05', 'auto_send' => true])
        ->assertSessionHasNoErrors();
});
