<?php

declare(strict_types=1);

use App\Enums\AccountRole;
use App\Enums\Currency;
use App\Enums\PaymentMethod;
use App\Ledger\Exceptions\LedgerException;
use App\Ledger\IntegrityCheck;
use App\Ledger\PayerLine;
use App\Ledger\Period;
use App\Ledger\Postings;
use App\Ledger\SettlementCalculator;
use App\Services\Fx\Conversions;
use App\Services\Fx\ForeignBalances;
use App\Services\Fx\Revaluations;
use App\Services\Invoicing\Invoices;
use App\Services\Invoicing\Receivables;
use App\Services\Tax\GstRefunds;
use App\Services\Tax\TaxReturns;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/*
| Multi-currency and export invoicing (D171–D175): a USD invoice paid at another rate posts the
| exchange difference, exports carry LUT or IGST, foreign-currency accounts and conversions,
| the year-end revaluation, and every report still balancing in INR.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('a USD invoice books the receivable in rupees at its rate, under LUT', function () {
    $books = invoicingBooks();
    addLut($books);
    $invoice = issueForeignInvoice($books, usdClient($books), [[3_600_00, 1800]], 83_250_000);

    expect($invoice->currency)->toBe(Currency::USD)
        ->and($invoice->export_option)->toBe('lut')
        ->and($invoice->foreign_total_minor)->toBe(3_600_00)
        ->and($invoice->subtotal_paise)->toBe(2_99_700_00)
        ->and($invoice->igst_paise)->toBe(0)
        ->and($invoice->payable_paise)->toBe(2_99_700_00)
        ->and($invoice->balance())->toBe(2_99_700_00)
        ->and($invoice->foreignBalance())->toBe(3_600_00)
        ->and(journalLines($invoice->journal_entry_id))->toBe([
            'Trade receivables — Acme Inc: Dr 29970000',
            'Income — Project: Cr 29970000 [p='.$books->aarav->id.']',
        ]);
});

test('paid at a different rate, the receipt posts the realised exchange gain or loss', function () {
    $books = invoicingBooks();
    addLut($books);
    $invoices = app(Invoices::class);
    $invoice = issueForeignInvoice($books, usdClient($books), [[3_600_00, 1800]], 83_250_000);

    // $1,000 arrives at ₹82: cleared at ₹83.25, so a ₹1,250 loss.
    $part = $invoices->receive($books->company, $invoice, CarbonImmutable::parse('2026-11-01'), 82_000_00, 0, null, $books->account, PaymentMethod::Bank, 'SWIFT 1', $books->admin, foreignMinor: 1_000_00);
    expect($part->settled_paise)->toBe(83_250_00)
        ->and($part->fx_paise)->toBe(-1_250_00)
        ->and(journalLines($part->journal_entry_id))->toBe([
            'Company account: Dr 8200000',
            'Trade receivables — Acme Inc: Cr 8325000',
            'Expenses — Exchange loss: Dr 125000 [p='.$books->aarav->id.']',
        ]);

    // The other $2,600 at ₹83.90: whatever is left on the receivable is cleared, the rest is gain.
    $rest = $invoices->receive($books->company, $invoice->fresh(), CarbonImmutable::parse('2026-11-10'), 2_18_140_00, 0, null, $books->account, PaymentMethod::Bank, 'SWIFT 2', $books->admin, foreignMinor: 2_600_00);
    $invoice->refresh();

    expect($rest->settled_paise)->toBe(2_99_700_00 - 83_250_00)
        ->and($rest->fx_paise)->toBe(2_18_140_00 - (2_99_700_00 - 83_250_00))
        ->and($invoice->balance())->toBe(0)
        ->and($invoice->foreignBalance())->toBe(0)
        ->and(roleBalance($books->company, AccountRole::Receivable))->toBe(0)
        ->and(app(IntegrityCheck::class)->run($books->company))->toBe([]);
});

test('a foreign receipt can’t carry TDS or be more than is owed in its currency', function () {
    $books = invoicingBooks();
    addLut($books);
    $invoice = issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000);
    $receive = fn (int $minor, int $tds = 0) => app(Invoices::class)->receive($books->company, $invoice->fresh(), CarbonImmutable::parse('2026-11-01'), 83_000_00, $tds, null, $books->account, PaymentMethod::Bank, null, $books->admin, foreignMinor: $minor);

    expect(fn () => $receive(1_000_01))->toThrow(ValidationException::class)
        ->and(fn () => $receive(1_000_00, 100_00))->toThrow(ValidationException::class);
});

test('a receipt into a USD account carries the dollars; converting them posts the gain against their cost', function () {
    $books = invoicingBooks();
    addLut($books);
    $usd = usdAccount($books);
    $invoice = issueForeignInvoice($books, usdClient($books), [[2_000_00, 1800]], 83_000_000);

    app(Invoices::class)->receive($books->company, $invoice, CarbonImmutable::parse('2026-11-01'), 1_67_000_00, 0, null, $usd, PaymentMethod::Bank, null, $books->admin, foreignMinor: 2_000_00);

    expect(app(ForeignBalances::class)->of($usd))->toBe(['foreign' => 2_000_00, 'carrying' => 1_67_000_00]);

    // Half converted at ₹84: cost ₹83,500, so ₹500 gain.
    $conversion = app(Conversions::class)->convert($books->company, $usd, $books->account, CarbonImmutable::parse('2026-11-05'), 1_000_00, 84_000_00, 'Deal 77', $books->admin);

    expect($conversion->carrying_paise)->toBe(83_500_00)
        ->and($conversion->fx_paise)->toBe(500_00)
        ->and(app(ForeignBalances::class)->of($usd))->toBe(['foreign' => 1_000_00, 'carrying' => 83_500_00])
        ->and(fn () => app(Conversions::class)->convert($books->company, $usd, $books->account, CarbonImmutable::parse('2026-11-06'), 1_000_01, 84_000_00, null, $books->admin))
        ->toThrow(ValidationException::class);

    app(Conversions::class)->delete($books->company, $conversion, $books->admin);

    expect(app(ForeignBalances::class)->of($usd))->toBe(['foreign' => 2_000_00, 'carrying' => 1_67_000_00])
        ->and(app(IntegrityCheck::class)->run($books->company))->toBe([]);
});

test('a foreign-currency account can’t be used for other postings', function () {
    $books = invoicingBooks();
    $usd = usdAccount($books);

    expect(fn () => app(Postings::class)->expense($books->company, CarbonImmutable::parse('2026-11-01'), category($books->company, 'expense', 'Software'), [PayerLine::company(10_000_00, $usd)]))
        ->toThrow(LedgerException::class);
});

test('without an LUT an export carries IGST, booked as due back, and a refund clears it', function () {
    $books = invoicingBooks();
    $invoice = issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000);

    expect($invoice->export_option)->toBe('igst')
        ->and($invoice->subtotal_paise)->toBe(83_000_00)
        ->and($invoice->igst_paise)->toBe(14_940_00)
        ->and($invoice->payable_paise)->toBe(83_000_00)
        ->and(journalLines($invoice->journal_entry_id))->toBe([
            'Trade receivables — Acme Inc: Dr 8300000',
            'IGST refund due: Dr 1494000',
            'Income — Project: Cr 8300000 [p='.$books->aarav->id.']',
            'GST output — IGST: Cr 1494000',
        ]);

    $gstr1 = app(TaxReturns::class)->gstr1($books->company, CarbonImmutable::parse('2026-10-01'));
    expect($gstr1['exports'][0]['igst'])->toBe(14_940_00)
        ->and($gstr1['exports'][0]['type'])->toBe('WPAY');

    $refund = app(GstRefunds::class)->record($books->company, CarbonImmutable::parse('2026-11-12'), 14_940_00, $books->account, 'RFD-06 1', $books->admin);
    expect(roleBalance($books->company, AccountRole::GstRefund))->toBe(0)
        ->and(fn () => app(GstRefunds::class)->record($books->company, CarbonImmutable::parse('2026-11-12'), 1_00, $books->account, null, $books->admin))->toThrow(ValidationException::class);

    app(GstRefunds::class)->delete($books->company, $refund, $books->admin);
    expect(roleBalance($books->company, AccountRole::GstRefund))->toBe(14_940_00);
});

test('choosing LUT with none in force is refused; the LUT export is listed WOPAY', function () {
    $books = invoicingBooks();

    expect(fn () => issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000, exportOption: 'lut'))
        ->toThrow(ValidationException::class);

    addLut($books);
    issueForeignInvoice($books, usdClient($books, 'Globex'), [[1_000_00, 1800]], 83_000_000);

    expect(app(TaxReturns::class)->gstr1($books->company, CarbonImmutable::parse('2026-10-01'))['exports'][0]['type'])->toBe('WOPAY');
});

test('credit notes on a USD invoice are in dollars at its rate; a write-off takes the rest', function () {
    $books = invoicingBooks();
    addLut($books);
    $invoices = app(Invoices::class);
    $invoice = issueForeignInvoice($books, usdClient($books), [[1_000_01, 1800]], 83_333_333);
    $line = $invoice->lines->first();

    $note = $invoices->credit($books->company, $invoice, CarbonImmutable::parse('2026-10-20'), 'Discount', [$line->id => 100_00], $books->admin);
    expect($note->foreign_total_minor)->toBe(100_00)
        ->and($note->total_paise)->toBe(Fx::toPaise(100_00, 83_333_333));

    $off = $invoices->writeOff($books->company, $invoice->fresh(), CarbonImmutable::parse('2026-11-01'), 900_01, 'Client gone', $books->admin);
    $invoice->refresh();

    expect($off->amount_paise)->toBe($invoice->payable_paise - $note->settled_paise)
        ->and($invoice->balance())->toBe(0)
        ->and($invoice->foreignBalance())->toBe(0)
        ->and(roleBalance($books->company, AccountRole::Receivable))->toBe(0);
});

test('the year-end revaluation restates open foreign balances and reverses the next day; the aging still ties', function () {
    $books = invoicingBooks();
    addLut($books, '2025-04-01', '2026-03-31');
    $usd = usdAccount($books);
    $invoice = issueForeignInvoice($books, usdClient($books), [[1_000_00, 1800]], 83_000_000, date: '2026-02-10');
    $other = issueForeignInvoice($books, usdClient($books, 'Globex'), [[500_00, 1800]], 83_000_000, date: '2026-02-12');
    app(Invoices::class)->receive($books->company, $other, CarbonImmutable::parse('2026-03-01'), 41_500_00, 0, null, $usd, PaymentMethod::Bank, null, $books->admin, foreignMinor: 500_00);

    $revaluations = app(Revaluations::class);
    $preview = $revaluations->preview($books->company, CarbonImmutable::parse('2026-03-31'), ['USD' => 85_000_000]);

    expect(array_column($preview, 'adjustment'))->toBe([2_000_00, 1_000_00]);

    expect(fn () => $revaluations->run($books->company, CarbonImmutable::parse('2026-03-30'), ['USD' => 85_000_000], $books->admin))->toThrow(ValidationException::class);

    $run = $revaluations->run($books->company, CarbonImmutable::parse('2026-03-31'), ['USD' => 85_000_000], $books->admin);
    $aging = app(Receivables::class);

    expect($run->net_paise)->toBe(3_000_00)
        ->and(roleBalance($books->company, AccountRole::Receivable, '2026-03-31'))->toBe(85_000_00)
        ->and(roleBalance($books->company, AccountRole::Receivable, '2026-04-01'))->toBe(83_000_00);

    foreach (['2026-03-31', '2026-04-01'] as $day) {
        $a = $aging->aging($books->company, CarbonImmutable::parse($day));
        expect($a['total'])->toBe($a['ledger'], $day);
    }

    expect(fn () => $revaluations->run($books->company, CarbonImmutable::parse('2026-03-31'), ['USD' => 85_000_000], $books->admin))->toThrow(ValidationException::class);

    $revaluations->undo($books->company, $run, $books->admin);

    expect(roleBalance($books->company, AccountRole::Receivable, '2026-03-31'))->toBe(83_000_00)
        ->and(app(IntegrityCheck::class)->run($books->company))->toBe([]);
});

test('JV settlement remainders still sum to zero with a USD receipt into a side’s account and its exchange gain', function () {
    $books = invoicingBooks(jv: true);
    addLut($books);
    $invoice = issueForeignInvoice($books, usdClient($books), [[2_000_00, 1800]], 83_000_000);
    app(Invoices::class)->receive($books->company, $invoice, CarbonImmutable::parse('2026-11-01'), 1_70_000_00, 0, null, $books->vertexAccount, PaymentMethod::Bank, null, $books->admin, foreignMinor: 2_000_00);

    $result = app(SettlementCalculator::class)->calculate($books->company, Period::fiscalYearOf($books->company, CarbonImmutable::parse('2026-11-01')));

    expect(array_sum(array_map(fn ($s) => $s->remaining, $result->sides)))->toBe(0)
        ->and(app(IntegrityCheck::class)->run($books->company))->toBe([]);
});
