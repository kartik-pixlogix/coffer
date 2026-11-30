<?php

declare(strict_types=1);

use App\Ledger\Exceptions\LedgerException;
use App\Ledger\IntegrityCheck;
use App\Ledger\PayerLine;
use App\Ledger\Postings;
use App\Models\BankLine;
use App\Models\BankReconciliation;
use App\Models\BankRule;
use App\Models\Expense;
use App\Models\MoneyAccount;
use App\Services\Bank\BankMatching;
use App\Services\Bank\BankReconciliations;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Matching and reconciliation (D177–D179): suggestions from the books, invoices, transfers and
| rules; lines matched or turned into entries; and the account reconciled (and locked) once the
| books agree with the statement.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function line(string $narrationPart): BankLine
{
    return BankLine::query()->with(['rule.category', 'journalEntry'])->get()->first(fn (BankLine $l) => str_contains($l->narration, $narrationPart)) ?? throw new LogicException($narrationPart);
}

test('rules tag new lines; an ignore rule ignores them, and applying rules makes the entries', function () {
    $books = bankBooks();
    BankRule::query()->create(['company_id' => $books->company->id, 'name' => 'AWS', 'contains' => 'aws', 'direction' => 'out', 'action' => 'expense', 'category_id' => category($books->company, 'expense', 'Software')->id, 'position' => 1]);
    BankRule::query()->create(['company_id' => $books->company->id, 'name' => 'Bank charges', 'contains' => 'CHRG', 'direction' => 'out', 'action' => 'ignore', 'position' => 2]);

    importStatement($books, hdfcCsv());

    expect(line('AWS')->bank_rule_id)->not->toBeNull()
        ->and(line('CHRG')->status)->toBe(BankLine::IGNORED)
        ->and(app(BankMatching::class)->suggest(line('AWS'))[0]['kind'])->toBe('rule');

    $this->actingAs($books->admin)->post(route('bank.apply-rules', $books->account->id))->assertRedirect();

    $aws = line('AWS');
    $expense = Expense::query()->sole();
    expect($aws->status)->toBe(BankLine::MATCHED)
        ->and($expense->amount_paise)->toBe(8_450_00)
        ->and($expense->category_id)->toBe(category($books->company, 'expense', 'Software')->id)
        ->and($aws->journal_entry_id)->not->toBeNull()
        ->and($aws->record_id)->toBe($expense->id);
});

test('an entry already in the books is suggested and matched; an invoice the line pays becomes a receipt', function () {
    $books = bankBooks();
    $postings = app(Postings::class);
    $rent = $postings->expense($books->company, CarbonImmutable::parse('2026-10-11'), category($books->company, 'expense', 'Office & misc'), [PayerLine::company(22_000_00, $books->account)]);
    $invoice = issueInvoice($books, invoicingClient($books->company, name: 'Northwind Analytics'), [[1_00_000_00, 1800]], '2026-09-20');
    importStatement($books, hdfcCsv());
    $matching = app(BankMatching::class);

    $suggestions = $matching->suggest(line('RENT'));
    expect($suggestions[0])->toMatchArray(['kind' => 'entry', 'id' => $rent->id]);

    $this->actingAs($books->admin)->post(route('bank.lines.update', line('RENT')), ['action' => 'match', 'entry_id' => $rent->id])->assertRedirect();
    expect(line('RENT')->status)->toBe(BankLine::MATCHED)->and(line('RENT')->journal_entry_id)->toBe($rent->id);

    // A second line can't take the same entry, and the amount must agree.
    expect(fn () => $matching->match(line('AWS'), $rent, $books->admin))->toThrow(ValidationException::class);

    $northwind = line('NORTHWIND');
    expect(collect($matching->suggest($northwind))->firstWhere('kind', 'invoice')['id'])->toBe($invoice->id);

    $this->post(route('bank.lines.update', $northwind), ['action' => 'receipt', 'invoice_id' => $invoice->id])->assertRedirect();
    expect($invoice->fresh()->balance())->toBe(0)->and(line('NORTHWIND')->status)->toBe(BankLine::MATCHED);

    $this->post(route('bank.lines.update', line('NORTHWIND')), ['action' => 'unmatch'])->assertRedirect();
    expect(line('NORTHWIND')->status)->toBe(BankLine::UNMATCHED)->and($invoice->fresh()->balance())->toBe(0);
});

test('lines become expenses, income or transfers through HTTP', function () {
    $books = bankBooks();
    $savings = MoneyAccount::query()->create(['company_id' => $books->company->id, 'name' => 'HDFC savings', 'kind' => 'bank', 'position' => 3]);
    importStatement($books, hdfcCsv());
    $this->actingAs($books->admin);

    $this->post(route('bank.lines.update', line('AWS')), ['action' => 'expense', 'category_id' => category($books->company, 'expense', 'Software')->id, 'description' => 'AWS October'])->assertRedirect();
    expect(Expense::query()->sole()->description)->toBe('AWS October');

    $this->post(route('bank.lines.update', line('NORTHWIND')), ['action' => 'income', 'category_id' => category($books->company, 'income', 'Project')->id])->assertSessionHasErrors('brought_in_by');
    $this->post(route('bank.lines.update', line('NORTHWIND')), ['action' => 'income', 'category_id' => category($books->company, 'income', 'Project')->id, 'brought_in_by' => $books->aarav->id])->assertRedirect();

    $this->post(route('bank.lines.update', line('RENT')), ['action' => 'transfer', 'money_account_id' => $savings->id])->assertRedirect();
    expect(line('RENT')->journalEntry->type->value)->toBe('transfer')
        ->and(app(IntegrityCheck::class)->run($books->company))->toBe([]);

    $this->post(route('bank.lines.update', line('CHRG')), ['action' => 'ignore'])->assertRedirect();
    $this->get(route('bank.show', $books->account->id))->assertInertia(fn (Assert $p) => $p->component('bank/account')->where('lines.total', 0));
});

test('the account reconciles once every line is in the books, and is then locked', function () {
    $books = bankBooks();
    importStatement($books, hdfcCsv());
    $this->actingAs($books->admin);
    $reconciliations = app(BankReconciliations::class);

    $before = $reconciliations->summary($books->account, CarbonImmutable::parse('2026-10-31'));
    expect($before['statement'])->toBe(4_87_532_30)->and($before['book'])->toBe(4_00_000_00)->and($before['unmatched']['count'])->toBe(4);

    $this->post(route('bank.reconcile', $books->account->id), ['reconciled_to' => '2026-10-31', 'statement_paise' => 4_87_532_30])->assertSessionHasErrors('statement_paise');

    $software = category($books->company, 'expense', 'Software')->id;
    $office = category($books->company, 'expense', 'Office & misc')->id;
    $this->post(route('bank.lines.update', line('NORTHWIND')), ['action' => 'income', 'category_id' => category($books->company, 'income', 'Project')->id, 'brought_in_by' => $books->aarav->id]);
    $this->post(route('bank.lines.update', line('AWS')), ['action' => 'expense', 'category_id' => $software]);
    $this->post(route('bank.lines.update', line('RENT')), ['action' => 'expense', 'category_id' => $office]);
    $this->post(route('bank.lines.update', line('CHRG')), ['action' => 'expense', 'category_id' => $office]);

    $after = $reconciliations->summary($books->account, CarbonImmutable::parse('2026-10-31'));
    expect($after['book'])->toBe($after['statement'])->and($after['difference'])->toBe(0)->and($after['unmatched']['count'])->toBe(0);

    $this->post(route('bank.reconcile', $books->account->id), ['reconciled_to' => '2026-10-31', 'statement_paise' => 4_87_532_30])->assertRedirect()->assertSessionHasNoErrors();

    // Locked: nothing on the account dated on or before 31 October.
    $postings = app(Postings::class);
    expect(fn () => $postings->expense($books->company, CarbonImmutable::parse('2026-10-20'), category($books->company, 'expense', 'Software'), [PayerLine::company(100_00, $books->account)]))
        ->toThrow(LedgerException::class);
    $postings->expense($books->company, CarbonImmutable::parse('2026-11-02'), category($books->company, 'expense', 'Software'), [PayerLine::company(100_00, $books->account)]);

    $this->post(route('bank.reconcile', $books->account->id), ['reconciled_to' => '2026-10-15', 'statement_paise' => 0])->assertSessionHasErrors('reconciled_to');

    $reconciliation = BankReconciliation::query()->sole();
    $this->delete(route('bank.reconciliations.destroy', $reconciliation))->assertRedirect();
    $postings->expense($books->company, CarbonImmutable::parse('2026-10-20'), category($books->company, 'expense', 'Software'), [PayerLine::company(100_00, $books->account)]);
});

test('rules are kept on the Bank page by those who manage it', function () {
    $books = bankBooks();
    $this->actingAs($books->admin);

    $this->post(route('bank.rules.store'), ['name' => 'Swiggy', 'contains' => 'SWIGGY', 'direction' => 'out', 'action' => 'expense', 'category_id' => category($books->company, 'income', 'Project')->id])
        ->assertSessionHasErrors('category_id');
    $this->post(route('bank.rules.store'), ['name' => 'Swiggy', 'contains' => 'SWIGGY', 'direction' => 'out', 'action' => 'expense', 'category_id' => category($books->company, 'expense', 'Office & misc')->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    $rule = BankRule::query()->sole();
    $this->put(route('bank.rules.update', $rule), ['name' => 'Food', 'contains' => 'SWIGGY', 'direction' => 'any', 'action' => 'ignore', 'active' => false])->assertRedirect();
    expect($rule->fresh()->action)->toBe('ignore')->and($rule->fresh()->active)->toBeFalse();

    $this->get(route('bank.index'))->assertInertia(fn (Assert $p) => $p->component('bank/index')->where('rules.0.name', 'Food'));
    $this->delete(route('bank.rules.destroy', $rule))->assertRedirect();
    expect(BankRule::query()->count())->toBe(0);
});
