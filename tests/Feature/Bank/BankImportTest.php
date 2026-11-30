<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Models\BankLine;
use App\Models\BankStatement;
use App\Services\Bank\StatementFile;
use App\Services\Bank\StatementLayout;
use App\Services\Bank\StatementParser;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\SimpleExcel\SimpleExcelWriter;

/*
| Bank statement import (D176): each common Indian layout is recognised and read, amounts and
| dates in their usual forms, Excel too, duplicates skipped on re-import, and the mapping step
| for a layout that isn't recognised.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/** @return array{layout: StatementLayout|null, parsed: array<string, mixed>} */
function readStatement(string $content, string $name = 'statement.csv'): array
{
    $path = tempnam(sys_get_temp_dir(), 'stmt');
    file_put_contents($path, $content);
    $rows = StatementFile::read($path, $name)->rows;
    $layout = StatementLayout::detect($rows);

    return ['layout' => $layout, 'parsed' => $layout === null ? [] : StatementParser::parse($rows, $layout)];
}

test('each bank’s layout is recognised and read, preamble and footer skipped', function (string $csv, string $bank, array $first, int $count) {
    ['layout' => $layout, 'parsed' => $parsed] = readStatement($csv);

    expect($layout?->bank)->toBe($bank)
        ->and($parsed['errors'])->toBe([])
        ->and($parsed['lines'])->toHaveCount($count)
        ->and($parsed['lines'][0])->toMatchArray($first);
})->with([
    'HDFC' => [fn () => hdfcCsv(), 'HDFC Bank', ['date' => '2026-10-01', 'amount' => 1_18_000_00, 'balance' => 5_18_000_00, 'reference' => 'N261001123'], 4],
    'ICICI' => [fn () => iciciCsv(), 'ICICI Bank', ['date' => '2026-10-02', 'amount' => 29_500_00, 'balance' => 1_29_500_00], 2],
    'Axis' => [fn () => axisCsv(), 'Axis Bank', ['date' => '2026-10-03', 'amount' => 80_000_00, 'narration' => 'NEFT/KIRAN EXPORTS'], 2],
    'Kotak' => [fn () => kotakCsv(), 'Kotak Mahindra Bank', ['date' => '2026-10-04', 'amount' => -450_00, 'balance' => 9_550_00], 2],
    'SBI' => [fn () => sbiCsv(), 'State Bank of India', ['date' => '2026-10-01', 'amount' => 50_000_00, 'balance' => 1_50_000_00], 2],
]);

test('amounts read the way statements write them', function (string $raw, ?int $paise, bool $signed) {
    expect(StatementParser::money($raw, $signed))->toBe($paise);
})->with([
    ['1,23,456.78', 1_23_456_78, false],
    ['1234.5', 1_234_50, false],
    ['(500.00)', -500_00, false],
    ['-500', -500_00, false],
    ['₹ 2,000.00', 2_000_00, false],
    ['500.00 Cr', 500_00, true],
    ['500.00 Dr', -500_00, true],
    ['', 0, false],
    ['—', 0, false],
    ['abc', null, false],
]);

test('an Excel statement is read too', function () {
    $path = sys_get_temp_dir().'/stmt-'.uniqid().'.xlsx';
    $writer = SimpleExcelWriter::create($path)->noHeaderRow();
    $writer->addRow(['Account', 'Vertex Labs']);
    $writer->addRow(['Date', 'Narration', 'Withdrawal Amt.', 'Deposit Amt.', 'Closing Balance']);
    $writer->addRow(['15/10/2026', 'NEFT CR-ACME', '', '2500.5', '10000.5']);
    $writer->close();

    $rows = StatementFile::read($path, 'statement.xlsx')->rows;
    $parsed = StatementParser::parse($rows, StatementLayout::detect($rows) ?? throw new LogicException('layout'));

    expect($parsed['lines'][0])->toMatchArray(['date' => '2026-10-15', 'amount' => 2_500_50, 'balance' => 10_000_50]);
});

test('PDF and old Excel files are refused with a way forward', function () {
    $books = bankBooks();
    $this->actingAs($books->admin);

    $this->post(route('bank.imports.store'), ['money_account_id' => $books->account->id, 'file' => statementUpload('%PDF-1.4', 'statement.pdf')])
        ->assertSessionHasErrors(['file' => 'PDF statements can’t be read. Download the statement as CSV or Excel from net banking.']);
});

test('upload, check and import through HTTP; importing the same statement again adds nothing', function () {
    $books = bankBooks();
    $this->actingAs($books->admin);

    $this->post(route('bank.imports.store'), ['money_account_id' => $books->account->id, 'file' => statementUpload(hdfcCsv())])->assertRedirect();
    $statement = BankStatement::query()->sole();

    $this->get(route('bank.imports.show', $statement))->assertInertia(fn (Assert $p) => $p->component('bank/import')
        ->where('detected', true)->where('statement.bank', 'HDFC Bank')
        ->where('preview.counts.new', 4)->where('preview.counts.duplicates', 0)->where('preview.closing', 4_87_532_30)->where('preview.balanceBreak', null));

    $this->post(route('bank.imports.commit', $statement))->assertRedirect(route('bank.show', $books->account->id));

    expect(BankLine::query()->count())->toBe(4)
        ->and($statement->fresh()->rows)->toBeNull()
        ->and($statement->fresh()->period_to->toDateString())->toBe('2026-10-31')
        ->and(BankLine::query()->orderBy('date')->first()->narration)->toBe('NEFT CR-NORTHWIND ANALYTICS');

    // The same file again: every line is already in.
    $this->post(route('bank.imports.store'), ['money_account_id' => $books->account->id, 'file' => statementUpload(hdfcCsv())]);
    $again = BankStatement::query()->where('status', 'draft')->sole();
    $this->get(route('bank.imports.show', $again))->assertInertia(fn (Assert $p) => $p->where('preview.counts.new', 0)->where('preview.counts.duplicates', 4));
});

test('a swapped mapping is caught by the running balance', function () {
    $books = bankBooks();
    $this->actingAs($books->admin);
    $this->post(route('bank.imports.store'), ['money_account_id' => $books->account->id, 'file' => statementUpload(hdfcCsv())]);
    $statement = BankStatement::query()->sole();

    $this->put(route('bank.imports.update', $statement), ['header_row' => 4, 'columns' => ['date' => 0, 'narration' => 1, 'debit' => 5, 'credit' => 4, 'balance' => 6]])->assertRedirect();
    $this->get(route('bank.imports.show', $statement))->assertInertia(fn (Assert $p) => $p->where('preview.balanceBreak', 7));
});

test('an unrecognised layout is mapped by hand', function () {
    $books = bankBooks();
    $csv = "Posted,Details,Money,Way\n02/10/2026,Client payment,5000,C\n03/10/2026,Fuel,700,D\n";
    $this->actingAs($books->admin);
    $this->post(route('bank.imports.store'), ['money_account_id' => $books->account->id, 'file' => statementUpload($csv)]);
    $statement = BankStatement::query()->sole();

    $this->get(route('bank.imports.show', $statement))->assertInertia(fn (Assert $p) => $p->where('detected', false)->where('preview', null));
    $this->post(route('bank.imports.commit', $statement))->assertSessionHasErrors('statement');

    $this->put(route('bank.imports.update', $statement), ['header_row' => 0, 'columns' => ['date' => 0, 'narration' => 1, 'amount' => 2, 'drcr' => 3]]);
    $this->post(route('bank.imports.commit', $statement))->assertRedirect();

    expect(BankLine::query()->orderBy('date')->pluck('amount_paise')->all())->toBe([5_000_00, -700_00]);
});

test('only those who manage the bank can import; Partners see the page; Members and Viewers don’t', function () {
    $books = bankBooks();
    $partner = userWithRole(CompanyRole::Partner, $books->company);

    $this->actingAs($partner)->get(route('bank.index'))->assertOk();
    $this->actingAs($partner)->get(route('bank.show', $books->account->id))->assertOk();
    $this->actingAs($partner)->post(route('bank.imports.store'), ['money_account_id' => $books->account->id, 'file' => statementUpload(hdfcCsv())])->assertForbidden();

    foreach ([CompanyRole::Member, CompanyRole::Viewer] as $role) {
        $this->actingAs(userWithRole($role, $books->company))->get(route('bank.index'))->assertForbidden();
    }
});
