<?php

declare(strict_types=1);

use App\Actions\Invoicing\SaveClient;
use App\Enums\ClientKind;
use App\Enums\GstSupply;
use App\Enums\PaymentMethod;
use App\Enums\QuoteStatus;
use App\Enums\RecurringFrequency;
use App\Mail\InvoiceMail;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceReminder;
use App\Models\InvoiceSettings;
use App\Services\Invoicing\BillingMath;
use App\Services\Invoicing\InvoiceMailer;
use App\Services\Invoicing\InvoicePdf;
use App\Services\Invoicing\Invoices;
use App\Services\Invoicing\Quotes;
use App\Services\Invoicing\RazorpayLinks;
use App\Services\Invoicing\RecurringInvoices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
| Quotes, recurring invoices, reminders, Razorpay links and webhooks, and the PDF (D166–D170).
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return list<array<string, mixed>> */
function retainerLines(object $books, int $paise = 50_000_00): array
{
    return BillingMath::lines($books->company->fresh(), GstSupply::Intra, [['description' => 'Monthly retainer', 'hsn_sac' => '998314', 'quantity' => '1', 'unit_paise' => $paise, 'rate_bps' => 1800]]);
}

test('a quote is numbered QT and converts into a draft invoice with the same lines', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $lines = retainerLines($books);
    $quotes = app(Quotes::class);

    $quote = $quotes->save($books->company, null, [
        'client_id' => $client->id, 'supply' => 'intra', 'place_of_supply' => '27', 'issue_date' => '2026-11-01', 'valid_until' => '2026-11-30',
        ...BillingMath::totals($lines),
    ], $lines, $books->admin);

    expect($quote->number)->toBe('QT/2026-27/0001');

    $quotes->mark($quote, QuoteStatus::Accepted);
    $invoice = $quotes->convert($books->company, $quote->fresh(), $books->admin);

    expect($invoice->isDraft())->toBeTrue()
        ->and($invoice->total_paise)->toBe(59_000_00)
        ->and($invoice->lines)->toHaveCount(1)
        ->and($quote->fresh()->status)->toBe(QuoteStatus::Converted)
        ->and(fn () => $quotes->convert($books->company, $quote->fresh(), $books->admin))->toThrow(ValidationException::class);
});

test('a recurring invoice issues on its date, catches up missed months and never twice', function () {
    Mail::fake();
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $lines = retainerLines($books);

    app(RecurringInvoices::class)->save($books->company, null, [
        'client_id' => $client->id, 'name' => 'Monthly retainer', 'frequency' => RecurringFrequency::Monthly->value, 'next_issue_on' => '2026-09-05',
        'category_id' => category($books->company, 'income', 'Consulting')->id, 'brought_in_by' => $books->aarav->id, 'auto_send' => true, 'active' => true,
        ...BillingMath::totals($lines),
    ], $lines, $books->admin);

    $issued = app(RecurringInvoices::class)->run(CarbonImmutable::parse('2026-11-15'));
    $again = app(RecurringInvoices::class)->run(CarbonImmutable::parse('2026-11-15'));

    expect(array_map(fn (Invoice $i) => $i->issue_date->toDateString(), $issued))->toBe(['2026-09-05', '2026-10-05', '2026-11-05'])
        ->and(array_map(fn (Invoice $i) => $i->number, $issued))->toBe(['INV/2026-27/0001', 'INV/2026-27/0002', 'INV/2026-27/0003'])
        ->and($again)->toBe([])
        ->and(Invoice::query()->where('company_id', $books->company->id)->count())->toBe(3);

    Mail::assertQueued(InvoiceMail::class, 3);
});

test('a recurring invoice stops after its end date', function () {
    $books = invoicingBooks();
    $lines = retainerLines($books);
    $series = app(RecurringInvoices::class)->save($books->company, null, [
        'client_id' => invoicingClient($books->company)->id, 'name' => 'Quarterly AMC', 'frequency' => RecurringFrequency::Quarterly->value,
        'next_issue_on' => '2026-05-01', 'ends_on' => '2026-09-30', 'category_id' => category($books->company, 'income', 'Project')->id,
        'brought_in_by' => $books->aarav->id, 'auto_send' => false, 'active' => true, ...BillingMath::totals($lines),
    ], $lines, $books->admin);

    $issued = app(RecurringInvoices::class)->run(CarbonImmutable::parse('2026-11-15'));

    expect($issued)->toHaveCount(2)->and($series->fresh()->active)->toBeFalse();
});

test('reminders follow the schedule, once per step, and skip paid invoices', function () {
    Mail::fake();
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $due = issueInvoice($books, $client, [[10_000_00, 1800]], '2026-10-27', terms: 15);     // due 11 Nov: 4 days overdue
    $paid = issueInvoice($books, $client, [[10_000_00, 1800]], '2026-10-20', terms: 15);
    app(Invoices::class)->receive($books->company, $paid, CarbonImmutable::parse('2026-10-30'), 11_800_00, 0, null, $books->account, PaymentMethod::Bank, null, $books->admin);

    $mailer = app(InvoiceMailer::class);

    // −3 (8 Nov) and 0 (11 Nov) have both passed: only the latest goes, both are marked.
    expect($mailer->remind(CarbonImmutable::parse('2026-11-15')))->toBe(1)
        ->and(InvoiceReminder::query()->where('invoice_id', $due->id)->pluck('offset_days')->sort()->values()->all())->toBe([-3, 0])
        ->and($mailer->remind(CarbonImmutable::parse('2026-11-16')))->toBe(0)
        ->and($mailer->remind(CarbonImmutable::parse('2026-11-18')))->toBe(1);

    Mail::assertQueued(InvoiceMail::class, fn (InvoiceMail $m) => $m->document->is($due) && $m->reminder === 7);
    Mail::assertQueued(InvoiceMail::class, 2);
});

test('reminders are off when the company turns them off', function () {
    Mail::fake();
    $books = invoicingBooks();
    issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]], '2026-10-01');
    InvoiceSettings::for($books->company)->fill(['reminders_enabled' => false])->save();

    expect(app(InvoiceMailer::class)->remind(CarbonImmutable::parse('2026-11-15')))->toBe(0);
});

test('a payment link asks Razorpay for what is owed with the company keys', function () {
    Http::fake(['api.razorpay.com/*' => Http::response(['id' => 'plink_123', 'short_url' => 'https://rzp.io/i/abc'])]);
    $books = invoicingBooks();
    InvoiceSettings::for($books->company)->fill(['razorpay_key_id' => 'rzp_test_abcdef123', 'razorpay_key_secret' => 'secret_xyz'])->save();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);

    $url = app(RazorpayLinks::class)->create($books->company, $invoice->load('client'));

    expect($url)->toBe('https://rzp.io/i/abc')->and($invoice->fresh()->payment_link_id)->toBe('plink_123');
    Http::assertSent(fn ($r) => $r->url() === 'https://api.razorpay.com/v1/payment_links'
        && $r['amount'] === 11_800_00 && $r['currency'] === 'INR'
        && $r->hasHeader('Authorization', 'Basic '.base64_encode('rzp_test_abcdef123:secret_xyz')));
});

test('the Razorpay webhook records the payment once, and refuses a bad signature', function () {
    Http::fake(['api.razorpay.com/*' => Http::response(['id' => 'plink_9', 'short_url' => 'https://rzp.io/i/9'])]);
    $books = invoicingBooks();
    $settings = InvoiceSettings::for($books->company);
    $settings->fill(['razorpay_key_id' => 'rzp_test_abcdef123', 'razorpay_key_secret' => 'k', 'razorpay_webhook_secret' => 'whsec_1', 'webhook_token' => Str::random(40)])->save();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);
    app(RazorpayLinks::class)->create($books->company, $invoice->load('client'));

    $body = json_encode(['event' => 'payment_link.paid', 'payload' => [
        'payment_link' => ['entity' => ['id' => 'plink_9', 'status' => 'paid']],
        'payment' => ['entity' => ['id' => 'pay_abc', 'amount' => 11_800_00, 'method' => 'upi', 'created_at' => CarbonImmutable::parse('2026-11-14 12:00', 'Asia/Kolkata')->getTimestamp()]],
    ]]);
    $url = route('webhooks.razorpay', $settings->webhook_token);
    $send = fn (string $signature) => $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => $signature], $body);

    $send('nope')->assertStatus(401);
    $send(hash_hmac('sha256', (string) $body, 'whsec_1'))->assertOk()->assertJson(['status' => 'recorded']);
    $send(hash_hmac('sha256', (string) $body, 'whsec_1'))->assertOk()->assertJson(['status' => 'duplicate']);

    $payment = InvoicePayment::query()->where('invoice_id', $invoice->id)->sole();
    expect($payment->gateway_payment_id)->toBe('pay_abc')
        ->and($payment->received_on->toDateString())->toBe('2026-11-14')
        ->and($invoice->fresh()->balance())->toBe(0);
});

test('the invoice PDF renders with the Rule 46 fields', function () {
    $books = invoicingBooks();
    InvoiceSettings::for($books->company)->fill(['upi_vpa' => 'vertex@hdfcbank', 'signatory' => 'Aarav Mehta'])->save();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[1_00_000_00, 1800]]);

    $pdf = app(InvoicePdf::class);
    $data = $pdf->data($books->company->fresh(), $invoice->load(['client', 'lines']));

    expect($data['title'])->toBe('Tax invoice')
        ->and($data['number'])->toBe('INV/2026-27/0001')
        ->and($data['supplier']['gstin'])->toBe('27AAJCV1234K1Z8')
        ->and($data['recipient']['gstin'])->toBe('27AABCA9999Z1Z5')
        ->and($data['placeOfSupply'])->toBe('Maharashtra (27)')
        ->and($data['lines'][0]['hsn'])->toBe('998314')
        ->and($data['totals']['words'])->toBe('Rupees One Lakh Eighteen Thousand Only')
        ->and($data['upi'])->not->toBeNull()
        ->and(substr($pdf->render($books->company->fresh(), $invoice), 0, 4))->toBe('%PDF');
});

test('amounts in words follow the Indian system', function () {
    expect(InvoicePdf::words(12_34_56_789_50))->toBe('Rupees Twelve Crore Thirty Four Lakh Fifty Six Thousand Seven Hundred Eighty Nine and Fifty Paise Only')
        ->and(InvoicePdf::words(100))->toBe('Rupees One Only');
});

test('client GSTINs are sealed at rest and a duplicate GSTIN is refused', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);

    expect(DB::table('clients')->where('id', $client->id)->value('gstin'))->toStartWith('cf1:')
        ->and(DB::table('clients')->where('id', $client->id)->value('email'))->toStartWith('cf1:');

    $save = app(SaveClient::class);
    $save->save($books->company, $client, ['name' => 'Asha Retail', 'kind' => ClientKind::Registered, 'gstin' => '27AABCA9999Z1Z5'], $books->admin);

    expect(fn () => $save->save($books->company, null, ['name' => 'Asha again', 'kind' => ClientKind::Registered, 'gstin' => '27AABCA9999Z1Z5'], $books->admin))
        ->toThrow(ValidationException::class);
});
