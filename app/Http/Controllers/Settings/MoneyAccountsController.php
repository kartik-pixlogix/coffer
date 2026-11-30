<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\Currency;
use App\Enums\MoneyAccountKind;
use App\Http\Controllers\Controller;
use App\Ledger\ChartOfAccounts;
use App\Ledger\FiscalYears;
use App\Models\FxConversion;
use App\Models\FxRevaluation;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Models\Side;
use App\Models\User;
use App\Services\Fx\Conversions;
use App\Services\Fx\ExchangeRates;
use App\Services\Fx\ForeignBalances;
use App\Services\Fx\Revaluations;
use App\Support\CurrentCompany;
use App\Support\Fx;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Money accounts (D172): the company's bank and cash accounts, each in rupees or
 * a foreign currency (an EEFC account), with balances; foreign currency converted to rupees;
 * and the optional year-end revaluation of foreign balances (D175). The company account and
 * each JV side's account come with the company: they can be renamed, not removed. No design
 * board covers it (v2): it uses the Settings card layout.
 */
final class MoneyAccountsController extends Controller
{
    public function index(CurrentCompany $current, ChartOfAccounts $chart, ForeignBalances $balances, ExchangeRates $rates, Revaluations $revaluations, FiscalYears $years): Response
    {
        $company = $current->require();
        $today = CarbonImmutable::today();
        $accounts = MoneyAccount::query()->with('side:id,name')->orderBy('position')->orderBy('id')->get();
        $yearEnd = $years->forDate($company, $today)->starts_on->subDay();
        $openYearEnd = $years->closedYearFor($company, $yearEnd) === null && $years->closedYearFor($company, $yearEnd->addDay()) === null;
        $done = FxRevaluation::query()->whereDate('revalued_on', $yearEnd->toDateString())->exists();

        return Inertia::render('settings/money-accounts', [
            'accounts' => $accounts->map(function (MoneyAccount $a) use ($balances) {
                $balance = $balances->of($a);

                return [
                    'id' => $a->id,
                    'name' => $a->name,
                    'kind' => $a->kind->value,
                    'currency' => $a->currency->value,
                    'bankLabel' => $a->bank_label,
                    'sideId' => $a->side_id,
                    'side' => $a->side?->name,
                    'archived' => $a->archived_at !== null,
                    'builtIn' => in_array($a->kind, [MoneyAccountKind::Company, MoneyAccountKind::Side], true),
                    'balancePaise' => $balance['carrying'],
                    'foreignMinor' => $a->currency->isHome() ? null : $balance['foreign'],
                    'hasEntries' => JournalLine::query()->where('account_id', app(ChartOfAccounts::class)->money($a)->id)->exists(),
                ];
            })->values(),
            'conversions' => FxConversion::query()->with(['fromAccount:id,name,currency', 'toAccount:id,name', 'voucherEntry:id,voucher_no'])
                ->orderByDesc('converted_on')->orderByDesc('id')->limit(50)->get()->map(fn (FxConversion $c) => [
                    'id' => $c->id,
                    'convertedOn' => $c->converted_on->toDateString(),
                    'from' => $c->fromAccount->name,
                    'to' => $c->toAccount->name,
                    'foreign' => Fx::format($c->foreign_minor, $c->fromAccount->currency),
                    'amountPaise' => $c->amount_paise,
                    'fxPaise' => $c->fx_paise,
                    'rate' => Fx::formatRate(Fx::rateOf($c->amount_paise, $c->foreign_minor)),
                    'reference' => $c->reference,
                    'voucher' => $c->voucher(),
                ])->values(),
            'revaluation' => [
                'yearEnd' => $yearEnd->toDateString(),
                'open' => $openYearEnd,
                'done' => $done,
                'rows' => $done ? [] : $revaluations->preview($company, $yearEnd),
                'suggested' => array_map(fn (?int $r) => $r === null ? null : Fx::formatRate($r), $rates->suggestions($company, $yearEnd)),
                'history' => FxRevaluation::query()->orderByDesc('revalued_on')->limit(10)->get()->map(fn (FxRevaluation $r) => [
                    'id' => $r->id,
                    'revaluedOn' => $r->revalued_on->toDateString(),
                    'reversedOn' => $r->reversed_on->toDateString(),
                    'netPaise' => $r->net_paise,
                    'canUndo' => $years->closedYearFor($company, $r->revalued_on) === null && $years->closedYearFor($company, $r->reversed_on) === null,
                ])->values(),
            ],
            'options' => [
                'currencies' => Currency::options(),
                'sides' => Side::query()->orderBy('position')->orderBy('id')->get()->map(fn (Side $s) => ['value' => (string) $s->id, 'label' => $s->name])->values(),
                'jv' => $company->isJv(),
            ],
            'today' => $today->toDateString(),
        ]);
    }

    public function store(Request $request, CurrentCompany $current): RedirectResponse
    {
        $company = $current->require();
        $data = $this->validated($request, $company->id, null);

        MoneyAccount::query()->create([
            ...$data,
            'company_id' => $company->id,
            'position' => (int) MoneyAccount::query()->max('position') + 1,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$data['name']} added"]);

        return back();
    }

    public function update(Request $request, MoneyAccount $moneyAccount, ChartOfAccounts $chart): RedirectResponse
    {
        $data = $this->validated($request, $moneyAccount->company_id, $moneyAccount);
        $used = JournalLine::query()->where('account_id', $chart->money($moneyAccount)->id)->exists();

        if ($used && ($data['currency'] !== $moneyAccount->currency->value || ($data['side_id'] ?? null) !== $moneyAccount->side_id)) {
            throw ValidationException::withMessages(['currency' => 'This account has entries, so its currency and side can’t change.']);
        }

        if (in_array($moneyAccount->kind, [MoneyAccountKind::Company, MoneyAccountKind::Side], true)) {
            $data = ['name' => $data['name'], 'bank_label' => $data['bank_label']];
        }

        $moneyAccount->update($data);
        $chart->money($moneyAccount)->update(['name' => $moneyAccount->name]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Account saved']);

        return back();
    }

    public function archive(Request $request, MoneyAccount $moneyAccount, ForeignBalances $balances): RedirectResponse
    {
        if (in_array($moneyAccount->kind, [MoneyAccountKind::Company, MoneyAccountKind::Side], true)) {
            throw ValidationException::withMessages(['account' => 'The company and side accounts can’t be archived.']);
        }

        $archive = $moneyAccount->archived_at === null;
        $balance = $balances->of($moneyAccount);

        if ($archive && ($balance['carrying'] !== 0 || $balance['foreign'] !== 0)) {
            throw ValidationException::withMessages(['account' => $moneyAccount->name.' still holds '.Money::format($balance['carrying']).'. Move the money out first.']);
        }

        $moneyAccount->update(['archived_at' => $archive ? now() : null]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $moneyAccount->name.($archive ? ' archived' : ' restored')]);

        return back();
    }

    public function convert(Request $request, CurrentCompany $current, Conversions $conversions): RedirectResponse
    {
        $company = $current->require();
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'from_account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)->whereNull('archived_at')],
            'to_account_id' => ['required', 'integer', Rule::exists('money_accounts', 'id')->where('company_id', $company->id)->whereNull('archived_at')],
            'converted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'foreign_minor' => ['required', 'integer', 'min:1', 'max:'.Money::MAX_PAISE],
            'amount_paise' => ['required', 'integer', 'min:1', 'max:'.Money::maxPaise()],
            'reference' => ['nullable', 'string', 'max:64'],
        ], [
            'foreign_minor.required' => 'Enter the amount converted.',
            'amount_paise.required' => 'Enter the rupees received.',
            'converted_on.before_or_equal' => 'A conversion can’t be dated in the future.',
        ]);

        $conversions->convert($company, MoneyAccount::query()->findOrFail((int) $data['from_account_id']), MoneyAccount::query()->findOrFail((int) $data['to_account_id']),
            CarbonImmutable::parse($data['converted_on']), (int) $data['foreign_minor'], (int) $data['amount_paise'], $data['reference'] ?? null, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Conversion recorded']);

        return back();
    }

    public function destroyConversion(Request $request, FxConversion $conversion, CurrentCompany $current, Conversions $conversions): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conversions->delete($current->require(), $conversion, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Conversion deleted']);

        return back();
    }

    public function revalue(Request $request, CurrentCompany $current, Revaluations $revaluations): RedirectResponse
    {
        $company = $current->require();
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'revalued_on' => ['required', 'date_format:Y-m-d'],
            'rates' => ['required', 'array'],
            'rates.*' => ['nullable', 'string', 'max:16'],
        ]);

        $rates = [];

        foreach ($data['rates'] as $currency => $value) {
            if (Currency::tryFrom((string) $currency) === null || $value === null || $value === '') {
                continue;
            }

            $rate = Fx::parseRate($value);

            if ($rate === null) {
                throw ValidationException::withMessages(["rates.{$currency}" => 'Enter the rupees per '.$currency.', like 84.25.']);
            }

            $rates[(string) $currency] = $rate;
        }

        $revaluation = $revaluations->run($company, CarbonImmutable::parse($data['revalued_on']), $rates, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Foreign balances revalued: '.($revaluation->net_paise >= 0 ? 'gain ' : 'loss ').Money::format(abs($revaluation->net_paise))]);

        return back();
    }

    public function undoRevaluation(Request $request, FxRevaluation $revaluation, CurrentCompany $current, Revaluations $revaluations): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $revaluations->undo($current->require(), $revaluation, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Revaluation undone']);

        return back();
    }

    /** @return array{name: string, kind: string, currency: string, bank_label: string|null, side_id: int|null} */
    private function validated(Request $request, int $companyId, ?MoneyAccount $account): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('money_accounts', 'name')->where('company_id', $companyId)->ignore($account?->id)],
            'kind' => ['required', Rule::in([MoneyAccountKind::Bank->value, MoneyAccountKind::Cash->value, ...($account !== null ? [$account->kind->value] : [])])],
            'currency' => ['required', Rule::enum(Currency::class)],
            'bank_label' => ['nullable', 'string', 'max:120'],
            'side_id' => ['nullable', 'integer', Rule::exists('sides', 'id')->where('company_id', $companyId)],
        ], [
            'name.required' => 'Name the account.',
            'name.unique' => 'Another account already has this name.',
        ]);

        return [
            'name' => trim((string) $data['name']),
            'kind' => (string) $data['kind'],
            'currency' => (string) $data['currency'],
            'bank_label' => isset($data['bank_label']) && trim((string) $data['bank_label']) !== '' ? trim((string) $data['bank_label']) : null,
            'side_id' => isset($data['side_id']) ? (int) $data['side_id'] : null,
        ];
    }
}
