<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AttributionMode;
use App\Enums\CategoryKind;
use App\Models\BankLine;
use App\Models\BankReconciliation;
use App\Models\BankRule;
use App\Models\BankStatement;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\Partner;
use App\Models\User;
use App\Services\Bank\BankImporter;
use App\Services\Bank\BankMatching;
use App\Services\Bank\BankReconciliations;
use App\Services\Bank\StatementFile;
use App\Services\Bank\StatementLayout;
use App\Support\CurrentCompany;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bank (D176–D180): each rupee account's imported statements and lines, matching, rules and
 * reconciliation. No design board covers it (v2): it uses the Income and Statements look.
 */
final class BankController extends Controller
{
    private const array FILTERS = ['unmatched', 'matched', 'ignored', 'all'];

    public function index(Request $request, BankReconciliations $reconciliations): Response
    {
        /** @var User $user */
        $user = $request->user();
        $today = CarbonImmutable::today();
        $counts = BankLine::query()->where('status', BankLine::UNMATCHED)->groupBy('money_account_id')->selectRaw('money_account_id, COUNT(*) as n')->pluck('n', 'money_account_id');
        $last = BankStatement::query()->where('status', 'imported')->groupBy('money_account_id')->selectRaw('money_account_id, MAX(period_to) as last')->pluck('last', 'money_account_id');

        return Inertia::render('bank/index', [
            'accounts' => MoneyAccount::query()->whereNull('archived_at')->where('currency', 'INR')->orderBy('position')->orderBy('id')->get()
                ->map(function (MoneyAccount $a) use ($counts, $last, $reconciliations, $today) {
                    $summary = $reconciliations->summary($a, $today);

                    return [
                        'id' => $a->id,
                        'name' => $a->name,
                        'bankLabel' => $a->bank_label,
                        'bookPaise' => $summary['book'],
                        'statementPaise' => $summary['statement'],
                        'unmatched' => (int) ($counts[$a->id] ?? 0),
                        'lastStatementTo' => isset($last[$a->id]) ? (string) $last[$a->id] : null,
                        'reconciledTo' => $summary['lockedTo'],
                    ];
                })->values(),
            'rules' => BankRule::query()->with(['category:id,name'])->orderBy('position')->orderBy('id')->get()->map(fn (BankRule $r) => [
                'id' => $r->id, 'name' => $r->name, 'contains' => $r->contains, 'direction' => $r->direction, 'action' => $r->action,
                'categoryId' => $r->category_id, 'category' => $r->category?->name, 'partnerId' => $r->partner_id, 'moneyAccountId' => $r->money_account_id, 'active' => $r->active,
            ])->values(),
            'drafts' => BankStatement::query()->where('status', 'draft')->with('moneyAccount:id,name')->latest('id')->limit(10)->get()
                ->map(fn (BankStatement $s) => ['id' => $s->id, 'fileName' => $s->file_name, 'account' => $s->moneyAccount->name, 'createdAt' => $s->created_at?->toIso8601String()])->values(),
            'options' => $this->options(),
            'abilities' => ['manage' => $user->can('action.bank.manage')],
        ]);
    }

    public function show(Request $request, MoneyAccount $moneyAccount, BankReconciliations $reconciliations, BankMatching $matching): Response
    {
        abort_unless($moneyAccount->currency->isHome(), 404);
        /** @var User $user */
        $user = $request->user();
        $filter = in_array($request->query('status'), self::FILTERS, true) ? (string) $request->query('status') : 'unmatched';
        $asOf = $this->date($request->query('as_of')) ?? CarbonImmutable::today();

        $lines = BankLine::query()->where('money_account_id', $moneyAccount->id)
            ->when($filter !== 'all', fn ($q) => $q->where('status', $filter))
            ->with(['rule.category', 'journalEntry:id,voucher_no,memo,type'])
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(50)->withQueryString()
            ->through(fn (BankLine $l) => [
                'id' => $l->id,
                'date' => $l->date->toDateString(),
                'narration' => $l->narration,
                'reference' => $l->reference,
                'amountPaise' => $l->amount_paise,
                'balancePaise' => $l->balance_paise,
                'status' => $l->status,
                'voucher' => $l->journalEntry?->voucher_no,
                'memo' => $l->journalEntry?->memo,
                'rule' => $l->rule?->name,
                'suggestions' => $matching->suggest($l),
            ]);

        return Inertia::render('bank/account', [
            'account' => ['id' => $moneyAccount->id, 'name' => $moneyAccount->name, 'bankLabel' => $moneyAccount->bank_label],
            'filter' => $filter,
            'lines' => $lines,
            'counts' => BankLine::query()->where('money_account_id', $moneyAccount->id)->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status'),
            'summary' => $reconciliations->summary($moneyAccount, $asOf),
            'reconciliations' => BankReconciliation::query()->where('money_account_id', $moneyAccount->id)->orderByDesc('reconciled_to')->limit(12)->get()
                ->map(fn (BankReconciliation $r) => ['id' => $r->id, 'reconciledTo' => $r->reconciled_to->toDateString(), 'statementPaise' => $r->statement_paise])->values(),
            'statements' => BankStatement::query()->where('money_account_id', $moneyAccount->id)->where('status', 'imported')->latest('id')->limit(12)->get()
                ->map(fn (BankStatement $s) => ['id' => $s->id, 'fileName' => $s->file_name, 'bank' => $s->bank, 'from' => $s->period_from?->toDateString(), 'to' => $s->period_to?->toDateString(), 'lines' => $s->lines_count, 'duplicates' => $s->duplicates_count])->values(),
            'transferAccounts' => MoneyAccount::query()->whereNull('archived_at')->where('currency', 'INR')->whereKeyNot($moneyAccount->id)
                ->where(fn ($q) => $moneyAccount->side_id === null ? $q->whereNull('side_id') : $q->where('side_id', $moneyAccount->side_id))
                ->orderBy('position')->get()->map(fn (MoneyAccount $a) => ['value' => (string) $a->id, 'label' => $a->name])->values(),
            'options' => $this->options(),
            'today' => CarbonImmutable::today()->toDateString(),
            'abilities' => ['manage' => $user->can('action.bank.manage')],
        ]);
    }

    public function upload(Request $request, CurrentCompany $current, BankImporter $importer): RedirectResponse
    {
        $this->authorizeManage($request);
        $company = $current->require();
        $data = $request->validate([
            'money_account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)->whereNull('archived_at')->where('currency', 'INR')],
            'file' => ['required', 'file', 'max:'.StatementFile::MAX_KB],
        ], ['file.max' => 'The file is too big: up to 5 MB.', 'money_account_id.exists' => 'Pick an active rupee account.']);
        /** @var User $user */
        $user = $request->user();
        $statement = $importer->upload($company, MoneyAccount::query()->findOrFail((int) $data['money_account_id']), $request->file('file'), $user);

        return to_route('bank.imports.show', $statement);
    }

    public function review(Request $request, BankStatement $statement, BankImporter $importer): Response|RedirectResponse
    {
        $this->authorizeManage($request);

        if ($statement->status !== 'draft') {
            return to_route('bank.show', $statement->money_account_id);
        }

        $rows = $statement->fileRows();
        $layout = $importer->layout($statement);
        $headerRow = $layout->headerRow ?? 0;

        return Inertia::render('bank/import', [
            'statement' => ['id' => $statement->id, 'fileName' => $statement->file_name, 'bank' => $statement->bank, 'account' => $statement->moneyAccount->name, 'accountId' => $statement->money_account_id],
            'detected' => $layout !== null,
            'headerRow' => $headerRow,
            'header' => $rows[$headerRow] ?? [],
            'sample' => array_slice($rows, 0, 12),
            'columns' => $layout === null ? array_fill_keys(StatementLayout::FIELDS, null) : $layout->columns,
            'problems' => $layout?->problems() ?? ['date' => 'Pick the header row and the columns.'],
            'preview' => $layout !== null && $layout->problems() === [] ? $this->previewProps($importer->preview($statement, $layout)) : null,
        ]);
    }

    public function map(Request $request, BankStatement $statement): RedirectResponse
    {
        $this->authorizeManage($request);
        $rows = $statement->fileRows();
        $data = $request->validate([
            'header_row' => ['required', 'integer', 'min:0', 'max:'.max(0, count($rows) - 1)],
            'columns' => ['required', 'array'],
            'columns.*' => ['nullable', 'integer', 'min:0', 'max:60'],
        ]);
        $layout = StatementLayout::fromInput((int) $data['header_row'], $data['columns'], $statement->bank);
        $statement->update(['layout' => ['headerRow' => $layout->headerRow, 'columns' => $layout->columns]]);

        return back();
    }

    public function import(Request $request, BankStatement $statement, BankImporter $importer): RedirectResponse
    {
        $this->authorizeManage($request);
        /** @var User $user */
        $user = $request->user();
        $layout = $importer->layout($statement) ?? throw ValidationException::withMessages(['statement' => 'Pick the header row and the columns first.']);
        $done = $importer->import($statement, $layout, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$done->lines_count} lines imported".($done->duplicates_count > 0 ? ", {$done->duplicates_count} already in" : '')]);

        return to_route('bank.show', $done->money_account_id);
    }

    public function discard(Request $request, BankStatement $statement): RedirectResponse
    {
        $this->authorizeManage($request);
        abort_unless($statement->status === 'draft', 404);
        $statement->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Upload discarded']);

        return to_route('bank.index');
    }

    public function act(Request $request, BankLine $line, CurrentCompany $current, BankMatching $matching): RedirectResponse
    {
        $this->authorizeManage($request);
        $company = $current->require();
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'action' => ['required', Rule::in(['match', 'expense', 'income', 'receipt', 'transfer', 'ignore', 'unmatch'])],
            'entry_id' => ['required_if:action,match', 'nullable', 'integer'],
            'invoice_id' => ['required_if:action,receipt', 'nullable', 'integer'],
            'category_id' => ['required_if:action,expense,income', 'nullable', 'integer'],
            'brought_in_by' => ['nullable', 'integer', Rule::exists('partners', 'id')->where('company_id', $company->id)->whereNull('archived_at')],
            'money_account_id' => ['required_if:action,transfer', 'nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:160'],
        ], ['category_id.required_if' => 'Pick a category.', 'entry_id.required_if' => 'Pick the entry.', 'invoice_id.required_if' => 'Pick the invoice.', 'money_account_id.required_if' => 'Pick the other account.']);

        $text = isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null;

        match ($data['action']) {
            'match' => $matching->match($line, JournalEntry::query()->findOrFail((int) $data['entry_id']), $user),
            'expense' => $matching->expense($company, $line, (int) $data['category_id'], $text, $user),
            'income' => $matching->income($company, $line, (int) $data['category_id'], isset($data['brought_in_by']) ? (int) $data['brought_in_by'] : null, $text, $user),
            'receipt' => $matching->receipt($company, $line, Invoice::query()->findOrFail((int) $data['invoice_id']), $user),
            'transfer' => $matching->transfer($company, $line, MoneyAccount::query()->findOrFail((int) $data['money_account_id']), $user),
            'ignore' => $matching->ignore($line, $user),
            'unmatch' => $matching->unmatch($line),
            default => throw new \LogicException('Unknown bank line action.'),
        };

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($data['action']) {
            'ignore' => 'Line ignored',
            'unmatch' => 'Line unmatched',
            default => 'Line matched',
        }]);

        return back();
    }

    public function applyRules(Request $request, MoneyAccount $moneyAccount, CurrentCompany $current, BankMatching $matching): RedirectResponse
    {
        $this->authorizeManage($request);
        /** @var User $user */
        $user = $request->user();
        $done = $matching->applyRules($current->require(), $moneyAccount, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => $done === 0 ? 'No lines waiting on a rule' : "{$done} lines turned into entries by rules"]);

        return back();
    }

    public function storeRule(Request $request, CurrentCompany $current): RedirectResponse
    {
        $this->authorizeManage($request);
        $company = $current->require();
        /** @var User $user */
        $user = $request->user();
        BankRule::query()->create([...$this->ruleData($request, $company->id), 'company_id' => $company->id, 'position' => (int) BankRule::query()->max('position') + 1, 'created_by' => $user->id]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rule added. It applies to lines imported from now on.']);

        return back();
    }

    public function updateRule(Request $request, BankRule $rule, CurrentCompany $current): RedirectResponse
    {
        $this->authorizeManage($request);
        $rule->update($this->ruleData($request, $current->require()->id));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rule saved']);

        return back();
    }

    public function destroyRule(Request $request, BankRule $rule): RedirectResponse
    {
        $this->authorizeManage($request);
        $rule->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Rule deleted']);

        return back();
    }

    public function reconcile(Request $request, MoneyAccount $moneyAccount, CurrentCompany $current, BankReconciliations $reconciliations): RedirectResponse
    {
        $this->authorizeManage($request);
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'reconciled_to' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'statement_paise' => ['required', 'integer', 'min:-'.Money::MAX_PAISE, 'max:'.Money::MAX_PAISE],
        ]);
        $done = $reconciliations->reconcile($current->require(), $moneyAccount, CarbonImmutable::parse($data['reconciled_to']), (int) $data['statement_paise'], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => $moneyAccount->name.' reconciled to '.$done->reconciled_to->format('j M Y')]);

        return back();
    }

    public function undoReconciliation(Request $request, BankReconciliation $reconciliation, BankReconciliations $reconciliations): RedirectResponse
    {
        $this->authorizeManage($request);
        $reconciliations->undo($reconciliation);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Reconciliation undone; those dates are open again']);

        return back();
    }

    /** @return array<string, mixed> */
    private function ruleData(Request $request, int $companyId): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'contains' => ['required', 'string', 'min:2', 'max:80'],
            'direction' => ['required', Rule::in(['in', 'out', 'any'])],
            'action' => ['required', Rule::in(['expense', 'income', 'ignore'])],
            'category_id' => ['required_unless:action,ignore', 'nullable', 'integer', Rule::exists('categories', 'id')->where('company_id', $companyId)->whereNull('archived_at')],
            'partner_id' => ['nullable', 'integer', Rule::exists('partners', 'id')->where('company_id', $companyId)->whereNull('archived_at')],
            'money_account_id' => ['nullable', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $companyId)],
            'active' => ['boolean'],
        ], ['category_id.required_unless' => 'Pick the category entries go to.', 'contains.min' => 'Use at least two characters, like AWS.']);

        if ($data['action'] !== 'ignore' && isset($data['category_id'])) {
            $kind = Category::query()->whereKey($data['category_id'])->value('kind');
            $wanted = $data['action'] === 'expense' ? CategoryKind::Expense : CategoryKind::Income;

            if (($kind instanceof CategoryKind ? $kind : CategoryKind::tryFrom((string) $kind)) !== $wanted) {
                throw ValidationException::withMessages(['category_id' => 'Pick an '.$wanted->value.' category.']);
            }
        }

        return [
            'name' => trim((string) $data['name']),
            'contains' => trim((string) $data['contains']),
            'direction' => $data['direction'],
            'action' => $data['action'],
            'category_id' => $data['action'] === 'ignore' ? null : ($data['category_id'] ?? null),
            'partner_id' => $data['partner_id'] ?? null,
            'money_account_id' => $data['money_account_id'] ?? null,
            'active' => $request->has('active') ? $request->boolean('active') : true,
        ];
    }

    /** @return array<string, mixed> what the pickers offer */
    private function options(): array
    {
        $category = fn (CategoryKind $kind) => Category::query()->where('kind', $kind->value)->whereNull('archived_at')->orderBy('position')->orderBy('name')->get()
            ->map(fn (Category $c) => ['value' => (string) $c->id, 'label' => $c->name])->values();

        return [
            'expenseCategories' => $category(CategoryKind::Expense),
            'incomeCategories' => $category(CategoryKind::Income),
            'partners' => Partner::query()->whereNull('archived_at')->orderBy('position')->orderBy('id')->get()->map(fn (Partner $p) => ['value' => (string) $p->id, 'label' => $p->name])->values(),
            'accounts' => MoneyAccount::query()->whereNull('archived_at')->where('currency', 'INR')->orderBy('position')->orderBy('id')->get()->map(fn (MoneyAccount $a) => ['value' => (string) $a->id, 'label' => $a->name])->values(),
            'pooled' => app(CurrentCompany::class)->require()->attribution_mode === AttributionMode::JvPooled,
        ];
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function previewProps(array $preview): array
    {
        return [
            'counts' => $preview['counts'],
            'from' => $preview['from'],
            'to' => $preview['to'],
            'closing' => $preview['closing'],
            'balanceBreak' => $preview['balanceBreak'],
            'order' => $preview['order'],
            'errors' => array_slice($preview['errors'], 0, 20),
            'lines' => array_slice($preview['lines'], 0, 40),
        ];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value) : null;
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->can('action.bank.manage'), 403);
    }
}
