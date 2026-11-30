<?php

declare(strict_types=1);

use App\Enums\AccountRole;
use App\Enums\ClientKind;
use App\Enums\GstRegistration;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\TdsSection;
use App\Ledger\FiscalYears;
use App\Ledger\IntegrityCheck;
use App\Ledger\Period;
use App\Ledger\Reports;
use App\Ledger\SettlementCalculator;
use App\Models\Invoice;
use App\Services\Invoicing\Invoices;
use App\Services\Invoicing\Receivables;
use App\Services\Tax\TaxReturns;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/*
| Invoicing in the ledger (D166, D169): what issuing, receiving, crediting and writing off post,
| that invoice numbers are the gapless INV series, and that the aging, GSTR-1 and the JV
| settlement all still tie.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('issuing posts the receivable, income at the taxable value and GST output, numbered INV/2026-27/0001', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);

    $invoice = issueInvoice($books, $client, [[1_00_000_00, 1800], [20_000_00, 500]]);

    expect($invoice->number)->toBe('INV/2026-27/0001')
        ->and($invoice->status)->toBe('issued')
        ->and($invoice->total_paise)->toBe(1_00_000_00 + 18_000_00 + 20_000_00 + 1_000_00)
        ->and(journalLines($invoice->journal_entry_id))->toBe([
            'Trade receivables — Asha Retail: Dr 13900000',
            'Income — Project: Cr 12000000 [p='.$books->aarav->id.']',
            'GST output — CGST: Cr 950000',
            'GST output — SGST: Cr 950000',
        ])
        ->and(issueInvoice($books, $client, [[5_000_00, 1800]])->number)->toBe('INV/2026-27/0002');
});

test('an inter-state client is charged IGST and an export under LUT is zero-rated', function () {
    $books = invoicingBooks();
    addLut($books);
    $karnataka = invoicingClient($books->company, gstin: '29AABCK8888Z1Z5', name: 'Kiran Exports');
    $usa = invoicingClient($books->company, ClientKind::Foreign, name: 'Acme Inc');

    $inter = issueInvoice($books, $karnataka, [[50_000_00, 1800]]);
    $export = issueInvoice($books, $usa, [[2_00_000_00, 1800]]);

    expect($inter->igst_paise)->toBe(9_000_00)->and($inter->cgst_paise)->toBe(0)
        ->and($export->total_paise)->toBe(2_00_000_00)->and($export->gstPaise())->toBe(0)
        ->and($export->lines->first()->rate_bps)->toBe(1800);
});

test('a composition company charges no GST on its invoices', function () {
    $books = invoicingBooks();
    $books->company->update(['gst_registration' => GstRegistration::Composition]);

    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);

    expect($invoice->gstPaise())->toBe(0)->and($invoice->total_paise)->toBe(10_000_00);
});

test('a receipt with TDS clears the receivable, and the invoice shows paid', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    $invoice = issueInvoice($books, $client, [[1_00_000_00, 1800]]);

    $payment = app(Invoices::class)->receive($books->company, $invoice, CarbonImmutable::parse('2026-10-25'), 1_08_000_00, 10_000_00,
        TdsSection::Professional, $books->account, PaymentMethod::Bank, 'NEFT 123', $books->admin);

    expect(journalLines($payment->journal_entry_id))->toBe([
        $books->account->name.': Dr 10800000',
        'TDS receivable: Dr 1000000',
        'Trade receivables — Asha Retail: Cr 11800000',
    ])
        ->and($invoice->fresh()->balance())->toBe(0)
        ->and($invoice->fresh()->state())->toBe(InvoiceStatus::Paid)
        ->and(roleBalance($books->company, AccountRole::Receivable))->toBe(0);
});

test('a part payment leaves the rest owed; overpaying is refused', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[1_00_000_00, 1800]]);
    $invoices = app(Invoices::class);

    $invoices->receive($books->company, $invoice, CarbonImmutable::parse('2026-10-25'), 50_000_00, 0, null, $books->account, PaymentMethod::Upi, null, $books->admin);

    expect($invoice->fresh()->balance())->toBe(68_000_00)
        ->and($invoice->fresh()->state(CarbonImmutable::parse('2026-10-20')))->toBe(InvoiceStatus::PartPaid)
        ->and($invoice->fresh()->state())->toBe(InvoiceStatus::Overdue)
        ->and(fn () => $invoices->receive($books->company, $invoice, CarbonImmutable::parse('2026-10-26'), 70_000_00, 0, null, $books->account, PaymentMethod::Upi, null, $books->admin))
        ->toThrow(ValidationException::class);
});

test('deleting a receipt reverses it and the amount is owed again', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);
    $invoices = app(Invoices::class);
    $payment = $invoices->receive($books->company, $invoice, CarbonImmutable::parse('2026-10-25'), 11_800_00, 0, null, $books->account, PaymentMethod::Bank, null, $books->admin);

    $invoices->deletePayment($books->company, $payment, $books->admin);

    expect($invoice->fresh()->balance())->toBe(11_800_00)
        ->and(roleBalance($books->company, AccountRole::Receivable))->toBe(11_800_00)
        ->and(app(IntegrityCheck::class)->run($books->company))->toBe([]);
});

test('a credit note reverses the income and GST it covers, numbered CRN, line by line', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[1_00_000_00, 1800], [20_000_00, 1800]]);
    $lines = $invoice->lines;
    $invoices = app(Invoices::class);

    $note = $invoices->credit($books->company, $invoice, CarbonImmutable::parse('2026-10-28'), 'Discount agreed', [$lines[0]->id => 10_000_00], $books->admin);

    expect($note->number)->toBe('CRN/2026-27/0001')
        ->and($note->total_paise)->toBe(11_800_00)
        ->and(journalLines($note->journal_entry_id))->toBe([
            'Income — Project: Dr 1000000 [p='.$books->aarav->id.']',
            'GST output — CGST: Dr 90000',
            'GST output — SGST: Dr 90000',
            'Trade receivables — Asha Retail: Cr 1180000',
        ])
        ->and($invoice->fresh()->balance())->toBe(1_41_600_00 - 11_800_00)
        // The line has ₹90,000 left to credit; ₹95,000 is refused.
        ->and(fn () => $invoices->credit($books->company, $invoice, CarbonImmutable::parse('2026-10-29'), 'More', [$lines[0]->id => 95_000_00], $books->admin))
        ->toThrow(ValidationException::class);
});

test('crediting the whole invoice marks it cancelled by credit note', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);

    app(Invoices::class)->credit($books->company, $invoice, CarbonImmutable::parse('2026-10-28'), 'Cancelled', [$invoice->lines[0]->id => 10_000_00], $books->admin);

    expect($invoice->fresh()->state())->toBe(InvoiceStatus::Credited)
        ->and(roleBalance($books->company, AccountRole::Receivable))->toBe(0)
        ->and(roleBalance($books->company, AccountRole::GstOutput))->toBe(0);
});

test('a write-off posts bad debts attributed like the income, and can be undone', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);
    $invoices = app(Invoices::class);

    $row = $invoices->writeOff($books->company, $invoice, CarbonImmutable::parse('2026-11-10'), 11_800_00, 'Client closed down', $books->admin);

    expect(journalLines($row->journal_entry_id))->toBe([
        'Expenses — Bad debts: Dr 1180000 [p='.$books->aarav->id.']',
        'Trade receivables — Asha Retail: Cr 1180000',
    ])->and($invoice->fresh()->state())->toBe(InvoiceStatus::WrittenOff);

    $invoices->deleteWriteOff($books->company, $row, $books->admin);

    expect($invoice->fresh()->balance())->toBe(11_800_00);
});

test('issued invoices cannot be edited or deleted; drafts can', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[10_000_00, 1800]]);
    $invoices = app(Invoices::class);

    expect(fn () => $invoices->deleteDraft($invoice))->toThrow(ValidationException::class)
        ->and(fn () => $invoices->saveDraft($books->company, $invoice, [], [], $books->admin))->toThrow(ValidationException::class)
        ->and(fn () => $invoices->issue($books->company, $invoice, $books->admin))->toThrow(ValidationException::class);
});

test('the aging buckets by days overdue and ties to the receivable accounts', function () {
    $books = invoicingBooks();
    $asha = invoicingClient($books->company);
    $kiran = invoicingClient($books->company, gstin: '29AABCK8888Z1Z5', name: 'Kiran Exports');

    issueInvoice($books, $asha, [[10_000_00, 1800]], '2026-11-10');            // due 25 Nov: not yet due
    issueInvoice($books, $asha, [[20_000_00, 1800]], '2026-10-01');            // due 16 Oct: 30 days
    issueInvoice($books, $kiran, [[30_000_00, 1800]], '2026-08-01');           // due 16 Aug: 91 days
    $part = issueInvoice($books, $kiran, [[40_000_00, 1800]], '2026-09-01');   // due 16 Sep: 60 days
    app(Invoices::class)->receive($books->company, $part, CarbonImmutable::parse('2026-10-01'), 7_200_00, 0, null, $books->account, PaymentMethod::Bank, null, $books->admin);

    $aging = app(Receivables::class)->aging($books->company, CarbonImmutable::parse('2026-11-15'));

    expect($aging['buckets'])->toBe(['current' => 11_800_00, 'd30' => 23_600_00, 'd60' => 40_000_00, 'd90' => 0, 'older' => 35_400_00])
        ->and($aging['total'])->toBe($aging['ledger'])
        ->and($aging['ledger'])->toBe(roleBalance($books->company, AccountRole::Receivable))
        ->and(array_column($aging['clients'], 'name'))->toBe(['Kiran Exports', 'Asha Retail']);

    // As on an earlier date, the September receipt hadn't come in yet.
    $before = app(Receivables::class)->aging($books->company, CarbonImmutable::parse('2026-09-20'));
    expect($before['total'])->toBe(35_400_00 + 47_200_00)->and($before['total'])->toBe($before['ledger']);
});

test('GSTR-1 lists invoices and credit notes and ties to the output tax accounts', function () {
    $books = invoicingBooks();
    $asha = invoicingClient($books->company);
    $walkIn = invoicingClient($books->company, ClientKind::Unregistered, name: 'Walk-in', state: '27');
    $usa = invoicingClient($books->company, ClientKind::Foreign, name: 'Acme Inc');

    $b2b = issueInvoice($books, $asha, [[1_00_000_00, 1800], [10_000_00, 500]], '2026-10-05');
    issueInvoice($books, $walkIn, [[20_000_00, 1800]], '2026-10-06');
    issueInvoice($books, $usa, [[50_000_00, 1800]], '2026-10-07');
    app(Invoices::class)->credit($books->company, $b2b, CarbonImmutable::parse('2026-10-20'), 'Discount', [$b2b->lines[0]->id => 10_000_00], $books->admin);

    $gstr1 = app(TaxReturns::class)->gstr1($books->company, CarbonImmutable::parse('2026-10-01'));
    $output = -roleBalance($books->company, AccountRole::GstOutput, '2026-10-31');

    expect($gstr1['b2b'])->toHaveCount(2)
        ->and($gstr1['b2c'])->toHaveCount(1)
        ->and($gstr1['exports'])->toHaveCount(1)
        ->and($gstr1['credits'])->toHaveCount(1)
        ->and($gstr1['credits'][0]['against'])->toBe($b2b->number)
        ->and($gstr1['totals']['cgst'] + $gstr1['totals']['sgst'] + $gstr1['totals']['igst'])->toBe($output)
        ->and($gstr1['totals']['taxable'])->toBe(1_00_000_00 + 10_000_00 + 20_000_00 + 50_000_00 - 10_000_00);

    $three = app(TaxReturns::class)->gstr3b($books->company, CarbonImmutable::parse('2026-10-01'));
    expect($three['outwardTaxable']['taxable'])->toBe(1_20_000_00)->and($three['zeroRated']['taxable'])->toBe(50_000_00);
});

test('in a JV, invoices paid into a side account keep settlement remainders summing to zero', function () {
    $books = invoicingBooks(jv: true);
    $client = invoicingClient($books->company);
    $invoices = app(Invoices::class);

    $one = issueInvoice($books, $client, [[1_00_000_00, 1800]]);
    $two = issueInvoice($books, $client, [[60_000_00, 1800]]);
    $invoices->receive($books->company, $one, CarbonImmutable::parse('2026-10-20'), 1_18_000_00, 0, null, $books->vertexAccount, PaymentMethod::Bank, null, $books->admin);
    $invoices->receive($books->company, $two, CarbonImmutable::parse('2026-10-21'), 30_000_00, 0, null, $books->bluefinAccount, PaymentMethod::Bank, null, $books->admin);

    $period = Period::between(CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2027-03-31'));
    $result = app(SettlementCalculator::class)->calculate($books->company, $period);
    $remaining = array_sum(array_map(fn ($s) => $s->remaining, $result->sides));

    expect($remaining)->toBe(0)
        ->and(app(IntegrityCheck::class)->run($books->company))->toBe([])
        ->and(app(Reports::class)->balanceSheet($books->company, CarbonImmutable::parse('2026-11-15'))['balanced'])->toBeTrue();
});

test('the balance strip names receivables, so other movements stay zero', function () {
    $books = invoicingBooks();
    $invoice = issueInvoice($books, invoicingClient($books->company), [[1_00_000_00, 1800]]);
    app(Invoices::class)->receive($books->company, $invoice, CarbonImmutable::parse('2026-10-25'), 50_000_00, 0, null, $books->account, PaymentMethod::Bank, null, $books->admin);

    $f = app(Reports::class)->figures($books->company, Period::between(CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-11-15')));

    expect($f['receivables'])->toBe(-68_000_00)
        ->and($f['capitalAndLoans'] - $f['capital'] - $f['personal'] - $f['taxes'] - $f['receivables'])->toBe(0);
});

test('a closed year refuses invoices dated in it', function () {
    $books = invoicingBooks();
    $client = invoicingClient($books->company);
    app(FiscalYears::class)->forDate($books->company, CarbonImmutable::parse('2026-03-15'))->update(['closed_at' => now()]);

    expect(fn () => issueInvoice($books, $client, [[10_000_00, 1800]], '2026-03-15'))->toThrow(ValidationException::class);
});
