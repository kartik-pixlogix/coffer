<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\Capital\RecordCapitalMovement;
use App\Actions\Expenses\ExpenseData;
use App\Actions\Expenses\PayerInput;
use App\Actions\Expenses\RecordExpense;
use App\Actions\Income\IncomeData;
use App\Actions\Income\RecordIncome;
use App\Actions\Invoicing\SaveClient;
use App\Actions\Loans\LoanData;
use App\Actions\Loans\RecordLoan;
use App\Actions\Reimbursements\PayReimbursement;
use App\Actions\Settlements\RecordSettlementTransfer;
use App\Enums\CapitalMovementKind;
use App\Enums\ClientKind;
use App\Enums\PayerMode;
use App\Enums\PayerType;
use App\Enums\PaymentMethod;
use App\Enums\ProjectStatus;
use App\Enums\QuoteStatus;
use App\Enums\RecurringFrequency;
use App\Enums\TdsSection;
use App\Ledger\ChartOfAccounts;
use App\Ledger\OpeningBalance;
use App\Models\BankRule;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyLut;
use App\Models\Expense;
use App\Models\InvoiceSettings;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Member;
use App\Models\MoneyAccount;
use App\Models\Partner;
use App\Models\Project;
use App\Models\SalaryRun;
use App\Models\Side;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Bank\BankImporter;
use App\Services\Fx\Conversions;
use App\Services\Invoicing\BillingMath;
use App\Services\Invoicing\Invoices;
use App\Services\Invoicing\Quotes;
use App\Services\Invoicing\RecurringInvoices;
use App\Services\Security\SealedFields;
use App\Services\Tax\TaxDocuments;
use App\Services\Tax\TaxPayments;
use App\Services\Team\SalaryGenerator;
use App\Services\Timesheets\Hours;
use App\Support\CurrentCompany;
use App\Support\Fx;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Demo books for the design's figures (spec §24), made through the same Actions the
 * app uses (D57): Income and approved Expense records with payer lines, salary runs,
 * personal-card payouts, capital contributions and drawings, partner loans with
 * repayments, and a settlement transfer — each posting through LedgerPoster.
 *
 * Saarthi Portal JV, Apr–Oct 2026: income ₹62,10,000, expenses ₹43,67,650, net profit
 * ₹18,42,350. Vertex Labs collects ₹39,95,000 and pays ₹25,64,225; Bluefin collects
 * ₹22,15,000 and pays ₹18,03,425; after the ₹1,85,000 transfer in July, "Vertex Labs
 * owes Bluefin Infotech ₹3,24,600" (Settlements.dc.html). Capital and loans follow
 * CapitalAccounts.dc.html and PartnerLoans.dc.html. A few expenses stay pending or
 * rejected (they don't post) and two personal-card balances are left to pay out.
 */
class DemoBooksSeeder extends Seeder
{
    use Concerns\DemoOnly;

    /** Monthly income per side (Apr → Oct), in rupees. */
    private const array INCOME = [
        'Vertex Labs' => [520000, 560000, 610000, 545000, 600000, 575000, 585000],
        'Bluefin Infotech' => [300000, 310000, 330000, 300000, 340000, 315000, 320000],
    ];

    /** What each side pays in total (salaries and personal cards included), in paise. */
    private const array SPEND = [
        'Vertex Labs' => 25_64_225_00,
        'Bluefin Infotech' => 18_03_425_00,
    ];

    /** Hours billed each month by hourly members (fixed members cost their monthly rate). */
    private const array HOURS = [
        'Rohan Desai' => 160, 'Neha Joshi' => 160, 'Arjun Nair' => 120, 'Priya Menon' => 80,
        'Sana Qureshi' => 160, 'Tanvi Shah' => 100,
    ];

    private const array PROJECTS = ['Saarthi portal', 'Asha Retail store', 'Kiran Exports site'];

    private const array CLIENTS = [
        'Saarthi portal' => 'Saarthi Portal JV', 'Asha Retail store' => 'Asha Retail', 'Kiran Exports site' => 'Kiran Exports',
    ];

    /** Each member's usual project (spec §24 projects). */
    private const array WORKS_ON = [
        'Rohan Desai' => 'Saarthi portal', 'Neha Joshi' => 'Saarthi portal', 'Sana Qureshi' => 'Saarthi portal',
        'Dev Patel' => 'Kiran Exports site', 'Vivaan Kapoor' => 'Kiran Exports site',
        'Arjun Nair' => 'Asha Retail store', 'Priya Menon' => 'Asha Retail store', 'Tanvi Shah' => 'Asha Retail store',
    ];

    /** @var array<string, int> paise each side has paid so far */
    private array $spent = ['Vertex Labs' => 0, 'Bluefin Infotech' => 0];

    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly OpeningBalance $opening,
        private readonly SalaryGenerator $salaries,
        private readonly CurrentCompany $current,
        private readonly RecordIncome $income,
        private readonly RecordExpense $expenses,
        private readonly PayReimbursement $payouts,
        private readonly RecordCapitalMovement $capital,
        private readonly RecordLoan $loans,
        private readonly RecordSettlementTransfer $transfers,
        private readonly TaxDocuments $taxes,
        private readonly TaxPayments $taxPayments,
        private readonly Invoices $invoices,
        private readonly Quotes $quotes,
        private readonly RecurringInvoices $recurring,
        private readonly SaveClient $clients,
        private readonly Conversions $conversions,
        private readonly BankImporter $statements,
    ) {}

    public function run(): void
    {
        $this->refuseInProduction();

        $start = CarbonImmutable::create(2026, 4, 1);
        $aarav = User::query()->where('email', 'aarav@vertexlabs.in')->firstOrFail();

        foreach (Company::query()->orderBy('id')->get() as $company) {
            $this->chart->setUp($company);
            $this->opening->post($company, $start, $aarav);

            foreach (self::PROJECTS as $name) {
                Project::query()->withoutGlobalScopes()->firstOrCreate(
                    ['company_id' => $company->id, 'name' => $name],
                    ['client' => self::CLIENTS[$name], 'status' => ProjectStatus::Active],
                );
            }
        }

        $saarthi = Company::query()->where('name', 'Saarthi Portal JV')->firstOrFail();
        $vertexLabs = Company::query()->where('name', 'Vertex Labs Pvt Ltd')->firstOrFail();

        $this->current->run($saarthi, fn () => $this->saarthi($saarthi, $start, $aarav));
        $this->current->run($vertexLabs, fn () => $this->vertexLabs($vertexLabs, $start, $aarav));
    }

    private function saarthi(Company $company, CarbonImmutable $start, User $by): void
    {
        $sides = Side::query()->get()->keyBy('name');
        $partners = Partner::query()->get()->keyBy('name');
        $members = Member::query()->with('partner')->get();
        $projects = Project::query()->pluck('id', 'name');
        $vertex = $this->chart->sideAccount($sides['Vertex Labs']);
        $bluefin = $this->chart->sideAccount($sides['Bluefin Infotech']);
        $accounts = ['Vertex Labs' => $vertex, 'Bluefin Infotech' => $bluefin];
        $broughtBy = ['Vertex Labs' => ['Aarav Mehta', 'Ishita Rao'], 'Bluefin Infotech' => ['Kabir Shah', 'Meera Iyer']];
        $member = fn (string $name): Member => $members->firstWhere('name', $name) ?? throw new RuntimeException("No member {$name}.");

        // Capital in (CapitalAccounts.dc.html): first-year contributions into each side's account.
        foreach ([['Aarav Mehta', 2_00_000_00, 11], ['Kabir Shah', 2_00_000_00, 11], ['Ishita Rao', 1_50_000_00, 14], ['Meera Iyer', 1_50_000_00, 14]] as [$name, $amount, $day]) {
            $partner = $partners[$name];
            $this->capital->record($company, CapitalMovementKind::Contribution, $partner, $amount, $start->addDays($day), $this->accountOf($partner, $accounts), 'Initial capital', $by);
        }

        // Partner loans (PartnerLoans.dc.html).
        $l1 = $this->loans->lend($company, new LoanData($partners['Aarav Mehta'], 2_00_000_00, $start->addMonth()->addDay(), $vertex, 'salaries before Asha milestone 2', 40_000_00), $by);
        $this->loans->lend($company, new LoanData($partners['Kabir Shah'], 1_50_000_00, $start->addMonths(2)->addDays(17), $bluefin, 'server and licence prepayment', null, CarbonImmutable::create(2027, 3, 31)), $by);
        $l3 = $this->loans->lend($company, new LoanData($partners['Meera Iyer'], 1_00_000_00, $start->addDays(2), $bluefin, 'opening working capital', 50_000_00), $by);

        foreach (range(0, 6) as $month) {
            $monthStart = $start->addMonths($month);

            // Income into each side's account, brought in by its partners in turn.
            foreach (self::INCOME as $sideName => $amounts) {
                $half = intdiv($amounts[$month] * 100, 2);

                foreach ([$half, $amounts[$month] * 100 - $half] as $i => $amount) {
                    $project = self::PROJECTS[($month + $i) % 3];
                    $this->income->create($company, new IncomeData(
                        source: self::CLIENTS[$project].' — '.($i === 0 ? 'milestone' : 'retainer').' '.$monthStart->format('M Y'),
                        amountPaise: $amount,
                        receivedOn: $monthStart->addDays(4 + $i * 12),
                        categoryId: $this->category($company, 'income', $i === 0 ? 'Project' : 'Consulting')->id,
                        broughtInBy: $partners[$broughtBy[$sideName][($month + $i) % 2]]->id,
                        moneyAccountId: $accounts[$sideName]->id,
                        receivedBy: null,
                        projectId: $projects[$project],
                        notes: null,
                    ), $by);
                }
            }

            // Timesheets for the month, then salaries from them (spec §8.3; Auto expense rows, D43).
            $this->hours($company, $members, $monthStart, $monthStart->endOfMonth()->startOfDay(), $by);

            foreach ($members as $m) {
                $this->salaries->runMember($company, $m, $monthStart, $by);
                $this->spent[$this->sideOf($m, $sides)] += (int) SalaryRun::query()
                    ->where('member_id', $m->id)->whereDate('month', $monthStart->toDateString())->value('amount_paise');
            }

            // Running costs from each side's account.
            foreach (['Vertex Labs' => [['Software', 18_450_00, 'GitHub, Figma and Vercel'], ['Marketing', 35_000_00, 'LinkedIn ads'], ['Office & misc', 22_000_00, 'Co-working desks']], 'Bluefin Infotech' => [['Software', 24_300_00, 'AWS and Jira'], ['Hardware', 15_000_00, 'Test devices lease'], ['Office & misc', 18_500_00, 'Office rent share']]] as $sideName => $costs) {
                foreach ($costs as $i => [$category, $amount, $what]) {
                    $this->approved($company, $by, $what.' — '.$monthStart->format('M Y'), $category, $monthStart->addDays(8 + $i * 5), [$this->fromAccount($accounts[$sideName], $amount)], PayerMode::Company);
                    $this->spent[$sideName] += $amount;
                }
            }
        }

        $rohan = $member('Rohan Desai');
        $sana = $member('Sana Qureshi');

        // Paid personally, then reimbursed: a member's travel and a partner's AWS bill.
        $this->approved($company, $by, 'Client visit — Asha Retail', 'Travel', $start->addMonths(5)->addDays(3), [new PayerInput(PayerType::Member, null, $rohan->id, null, 4_200_00)], PayerMode::Full, $projects['Asha Retail store']);
        $this->payouts->pay($company, $rohan, 4_200_00, $start->addMonths(5)->addDays(10), $vertex, 'NEFT 7731', $by);
        $this->spent['Vertex Labs'] += 4_200_00;

        $this->approved($company, $by, 'AWS — October bill', 'Software', $start->addMonths(6)->addDays(2), [new PayerInput(PayerType::Partner, $partners['Meera Iyer']->id, null, null, 18_450_00)], PayerMode::Full);
        $this->payouts->pay($company, $partners['Meera Iyer'], 18_450_00, $start->addMonths(6)->addDays(9), $bluefin, null, $by);
        $this->spent['Bluefin Infotech'] += 18_450_00;

        // Still to pay back: shown on Expenses' "Owed for personal cards" (D50).
        $this->approved($company, $by, 'iPhone test device case and cables', 'Hardware', $start->addMonths(6)->addDays(16), [new PayerInput(PayerType::Member, null, $sana->id, null, 3_600_00)], PayerMode::Full, $projects['Saarthi portal']);
        $this->approved($company, $by, 'Figma — annual seat', 'Software', $start->addMonths(6)->addDays(18), [new PayerInput(PayerType::Partner, $partners['Kabir Shah']->id, null, null, 12_980_00)], PayerMode::Full);
        $this->spent['Bluefin Infotech'] += 3_600_00 + 12_980_00;

        // Whatever is left of each side's spend lands as travel and marketing (keeps the design totals exact).
        foreach ($accounts as $sideName => $account) {
            $rest = self::SPEND[$sideName] - $this->spent[$sideName];

            if ($rest <= 0) {
                throw new RuntimeException("Demo spend for {$sideName} overshoots by ".(-$rest).' paise.');
            }

            $travel = intdiv($rest, 3);
            $this->approved($company, $by, 'Team travel — site visits', 'Travel', $start->addMonths(4)->addDays(14), [$this->fromAccount($account, $travel)], PayerMode::Company);
            $this->approved($company, $by, 'Launch campaign', 'Marketing', $start->addMonths(6)->addDays(14), [$this->fromAccount($account, $rest - $travel)], PayerMode::Company);
        }

        // Waiting for a decision, and turned down (neither posts).
        $ishitaUser = User::query()->where('email', 'ishita@vertexlabs.in')->first() ?? $by;
        $rohanUser = User::query()->where('email', 'rohan@vertexlabs.in')->first() ?? $by;
        $this->submitted($company, $rohanUser, 'MacBook Air for QA', 'Hardware', CarbonImmutable::create(2026, 11, 9), [new PayerInput(PayerType::Member, null, $rohan->id, null, 1_14_900_00)]);
        $this->submitted($company, $ishitaUser, 'BrowserStack — team plan', 'Software', CarbonImmutable::create(2026, 11, 12), [$this->fromAccount($vertex, 12_500_00)], PayerMode::Company);
        $this->submitted($company, $ishitaUser, 'Client dinner — Kiran Exports', 'Travel', CarbonImmutable::create(2026, 11, 13), [new PayerInput(PayerType::Partner, $partners['Ishita Rao']->id, null, null, 6_850_00)]);
        $rejected = $this->submitted($company, $rohanUser, 'Noise-cancelling headphones', 'Hardware', CarbonImmutable::create(2026, 10, 27), [new PayerInput(PayerType::Member, null, $rohan->id, null, 24_990_00)]);
        $this->expenses->reject($rejected, 'Personal equipment isn’t covered. Use the office pair.', $by);

        // Drawings at the end of Q2 (CapitalAccounts.dc.html).
        foreach ([['Aarav Mehta', 1_50_000_00], ['Kabir Shah', 1_20_000_00], ['Ishita Rao', 80_000_00], ['Meera Iyer', 60_000_00]] as [$name, $amount]) {
            $partner = $partners[$name];
            $this->capital->record($company, CapitalMovementKind::Drawing, $partner, $amount, CarbonImmutable::create(2026, 9, 30), $this->accountOf($partner, $accounts), 'Q2 drawing · bank transfer', $by);
        }

        // Loan repayments: L-03 closes on 30 Sep; L-01 pays ₹40,000 a month from August.
        $this->loans->repay($company, $l3, 50_000_00, CarbonImmutable::create(2026, 6, 30), $bluefin, null, $by);
        $this->loans->repay($company, $l3, 50_000_00, CarbonImmutable::create(2026, 9, 30), $bluefin, null, $by);

        foreach ([[8, 31], [9, 30], [10, 31]] as [$m, $d]) {
            $this->loans->repay($company, $l1, 40_000_00, CarbonImmutable::create(2026, $m, $d), $vertex, null, $by);
        }

        // One settlement already made in July.
        $this->transfers->record($company, $sides['Vertex Labs'], $sides['Bluefin Infotech'], 1_85_000_00, CarbonImmutable::create(2026, 7, 10), 'UTR HDFC260710001834', $by);

        // This month so far: daily hours up to today, no salary yet (it runs on the 1st).
        $today = CarbonImmutable::today();
        $this->hours($company, $members, $today->startOfMonth(), $today, $by, daily: true);
    }

    private function vertexLabs(Company $company, CarbonImmutable $start, User $by): void
    {
        $account = $this->chart->companyAccount($company);
        $partners = Partner::query()->get()->keyBy('name');
        $project = Project::query()->where('name', 'Kiran Exports site')->value('id');

        foreach (range(0, 6) as $month) {
            $day = $start->addMonths($month);
            // Dummy GST and TDS (D159–D164): an in-state client billed with 18% GST, who holds
            // back 10% TDS (194J); the income itself is the same taxable value as before.
            $sale = $this->taxes->forIncome($company, [
                'party' => 'registered', 'gstin' => '27AABCK4321M1Z6', 'invoice_no' => 'VL/26-27/'.str_pad((string) ($month + 1), 3, '0', STR_PAD_LEFT),
                'invoice_date' => $day->addDays(1)->toDateString(), 'hsn_sac' => '998314', 'rate_bps' => 1800,
                'taxable_paise' => 1_20_000_00 + $month * 5_000_00, 'tds_section' => '194J_professional',
            ]);
            $this->income->create($company, new IncomeData(
                source: 'Kiran Exports — '.$day->format('M Y').' invoice',
                amountPaise: $sale['received'],
                receivedOn: $day->addDays(6),
                categoryId: $this->category($company, 'income', 'Project')->id,
                broughtInBy: $partners['Aarav Mehta']->id,
                moneyAccountId: $account->id,
                receivedBy: null,
                projectId: is_numeric($project) ? (int) $project : null,
                notes: null,
                tax: $sale['attributes'],
            ), $by);
            // Cloud tools billed from abroad: reverse charge, with input credit.
            $tools = $this->taxes->forExpense($company, ['party' => 'foreign', 'invoice_no' => 'AWS-'.$day->format('Ym'), 'hsn_sac' => '998315', 'rate_bps' => 1800, 'taxable_paise' => 12_500_00, 'itc' => true], 12_500_00);
            $this->approved($company, $by, 'Tools — '.$day->format('M Y'), 'Software', $day->addDays(10), [$this->fromAccount($account, 12_500_00)], PayerMode::Company, tax: $tools['attributes']);
        }

        // A freelance designer's bill with 194J TDS held back.
        $audit = $start->addMonths(6)->addDays(14);
        $designer = $this->taxes->forExpense($company, [
            'party' => 'unregistered', 'state' => '27', 'invoice_no' => 'FD-118', 'rate_bps' => 0, 'taxable_paise' => 40_000_00,
            'tds_section' => '194J_professional', 'deductee_pan' => 'ABCPD1234E',
        ], 40_000_00);
        $this->approved($company, $by, 'UX audit — freelance designer', 'Office & misc', $audit, [$this->fromAccount($account, 36_000_00)], PayerMode::Company, amount: 40_000_00, tax: $designer['attributes']);

        $this->invoicing($company, $account, $partners['Aarav Mehta'], $by);

        // GST for each closed month paid on the 20th of the next (set-off first, then cash).
        foreach (range(0, 5) as $month) {
            $period = $start->addMonths($month);
            $this->taxPayments->payGst($company, $period, $period->addMonth()->setDay(20), $account, 'CPIN'.$period->format('Ym').'01', $by);
        }

        $this->bank($company, $account, $by);
    }

    /**
     * Vertex Labs bank demo (D176–D180): October's HDFC statement for the company account, made
     * from the month's own entries (so each line has a match to suggest) plus the bank's SMS
     * charge, and a rule that files bank charges.
     */
    private function bank(Company $company, MoneyAccount $account, User $by): void
    {
        $chartId = $this->chart->money($account)->id;
        $from = CarbonImmutable::create(2026, 10, 1);
        $to = CarbonImmutable::create(2026, 10, 31);
        $balance = (int) JournalLine::query()->withoutGlobalScope('company')->where('account_id', $chartId)->whereDate('date', '<', $from->toDateString())->sum(DB::raw('debit_paise - credit_paise'));
        $moves = JournalLine::query()->withoutGlobalScope('company')->toBase()->where('account_id', $chartId)->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('journal_entry_id', 'date')->selectRaw('journal_entry_id, date, SUM(debit_paise - credit_paise) as amount')->orderBy('date')->orderBy('journal_entry_id')->get();
        $memos = JournalEntry::query()->withoutGlobalScope('company')->whereIn('id', $moves->pluck('journal_entry_id'))->pluck('memo', 'id');
        $money = fn (int $paise) => number_format(abs($paise) / 100, 2, '.', '');
        $rows = ['HDFC BANK Ltd.', 'Account No : 50200012345678', 'Statement From : 01/10/2026 To : 31/10/2026', '', 'Date,Narration,Chq./Ref.No.,Value Dt,Withdrawal Amt.,Deposit Amt.,Closing Balance'];

        foreach ($moves as $i => $move) {
            $amount = (int) $move->amount;

            if ($amount === 0) {
                continue;
            }

            $balance += $amount;
            $date = CarbonImmutable::parse((string) $move->date)->format('d/m/y');
            $narration = str_replace(',', ' ', mb_strtoupper(mb_substr((string) ($memos[$move->journal_entry_id] ?? 'TRANSFER'), 0, 40)));
            $rows[] = implode(',', [$date, ($amount > 0 ? 'NEFT CR-' : 'NEFT DR-').$narration, 'HDFC'.str_pad((string) ($i + 1), 8, '0', STR_PAD_LEFT), $date,
                $amount < 0 ? $money($amount) : '', $amount > 0 ? $money($amount) : '', $money($balance)]);
        }

        $balance -= 17_70;
        $rows[] = implode(',', ['31/10/26', 'CHRG: SMS ALERTS OCT', '', '31/10/26', '17.70', '', $money($balance)]);

        BankRule::query()->create(['company_id' => $company->id, 'name' => 'Bank charges', 'contains' => 'CHRG', 'direction' => 'out', 'action' => 'expense',
            'category_id' => $this->category($company, 'expense', 'Office & misc')->id, 'position' => 1, 'created_by' => $by->id]);

        $path = tempnam(sys_get_temp_dir(), 'hdfc');
        file_put_contents($path, implode("\n", $rows));
        $statement = $this->statements->upload($company, $account, new UploadedFile($path, 'HDFC-Oct-2026.csv', 'text/csv', null, true), $by);
        $this->statements->import($statement, $this->statements->layout($statement) ?? throw new LogicException('The demo statement wasn’t recognised.'), $by);
        @unlink($path);
    }

    /**
     * Vertex Labs invoicing demo (D165–D170), with dummy clients and settings: an inter-state
     * client paid with TDS held back, an export paid in full, an overdue invoice with a credit
     * note, a B2C invoice not yet due, a draft, a sent quote and a monthly retainer. Saarthi's
     * pinned figures are untouched. Phase 14 (D171–D175): a dummy LUT, Acme billed in US dollars
     * and paid into an EEFC account at a better rate, part of it converted to rupees.
     */
    private function invoicing(Company $company, MoneyAccount $account, Partner $aarav, User $by): void
    {
        InvoiceSettings::for($company)->fill([
            'payment_terms_days' => 15,
            'upi_vpa' => 'vertexlabs@hdfcbank',
            'signatory' => 'Aarav Mehta, Director',
            'bank_details' => "Vertex Labs Pvt Ltd\nHDFC Bank, Baner, Pune\nA/c 50200012345678 · IFSC HDFC0001234",
            'footer' => 'CIN U72900PN2021PTC123456 · accounts@vertexlabs.in',
            'webhook_token' => Str::random(40),
        ])->save();

        $client = fn (array $fields) => $this->clients->save($company, null, [
            'legal_name' => null, 'gstin' => null, 'state_code' => null, 'country' => 'India', 'contact_name' => null, 'cc_emails' => null,
            'phone' => null, 'payment_terms_days' => null, 'notes' => null, ...$fields,
        ], $by);

        $northwind = $client(['name' => 'Northwind Analytics', 'legal_name' => 'Northwind Analytics Pvt Ltd', 'kind' => ClientKind::Registered, 'gstin' => '29AACCN2345L1Z3', 'state_code' => '29',
            'billing_address' => "2nd floor, Prestige Tech Park\nOuter Ring Road, Bengaluru 560103", 'contact_name' => 'Priya Nair', 'email' => 'accounts@northwind.example', 'payment_terms_days' => 30]);
        $acme = $client(['name' => 'Acme Inc', 'kind' => ClientKind::Foreign, 'country' => 'USA', 'currency' => 'USD', 'billing_address' => "500 Market Street\nSan Francisco, CA 94105", 'contact_name' => 'Dana Lee', 'email' => 'ap@acme.example']);
        $kiran = $client(['name' => 'Kiran Exports', 'legal_name' => 'Kiran Exports LLP', 'kind' => ClientKind::Registered, 'gstin' => '27AABCK4321M1Z6', 'state_code' => '27',
            'billing_address' => "Plot 14, MIDC Bhosari\nPune 411026", 'email' => 'finance@kiran.example']);
        $rhea = $client(['name' => 'Rhea Kapoor', 'kind' => ClientKind::Unregistered, 'state_code' => '27', 'billing_address' => 'Koregaon Park, Pune', 'email' => 'rhea@example.com']);

        // A dummy letter of undertaking for 2026-27, so exports go out without IGST (D174).
        CompanyLut::query()->create(['company_id' => $company->id, 'arn' => 'AD270326012345K', 'filed_on' => '2026-03-28', 'valid_from' => '2026-04-01', 'valid_to' => '2027-03-31', 'created_by' => $by->id]);
        $eefc = MoneyAccount::query()->create(['company_id' => $company->id, 'name' => 'HDFC EEFC (USD)', 'kind' => 'bank', 'currency' => 'USD', 'bank_label' => 'HDFC ·· 7781', 'position' => 5]);

        $category = $this->category($company, 'income', 'Project')->id;
        $raise = function ($client, string $date, array $lines, bool $issue = true, ?int $terms = null, ?int $rate = null) use ($company, $category, $aarav, $by) {
            $supply = BillingMath::supply($company, $client);
            $priced = BillingMath::lines($company, $supply, $lines, $rate);
            $issued = CarbonImmutable::parse($date);
            $draft = $this->invoices->saveDraft($company, null, [
                'client_id' => $client->id, 'supply' => $supply->value, 'place_of_supply' => BillingMath::placeOfSupply($company, $client),
                'currency' => $client->currency->value, 'exchange_rate_micro' => $rate, 'foreign_total_minor' => BillingMath::foreignTotal($priced),
                'category_id' => $category, 'brought_in_by' => $aarav->id, 'issue_date' => $issued->toDateString(),
                'due_date' => $issued->addDays($terms ?? $this->invoices->terms($company, $client))->toDateString(),
                'terms' => 'Payment within the due date by bank transfer or UPI.', ...BillingMath::totals($priced),
            ], $priced, $by);

            return $issue ? $this->invoices->issue($company, $draft, $by) : $draft;
        };
        $line = fn (string $what, string $qty, int $price, string $unit = 'NOS', int $rate = 1800) => ['description' => $what, 'hsn_sac' => '998314', 'unit' => $unit, 'quantity' => $qty, 'unit_paise' => $price, 'rate_bps' => $rate];

        // Paid in September, with 10% TDS held back on the taxable value.
        $august = $raise($northwind, '2026-08-10', [$line('Analytics dashboard — design and build', '1', 2_00_000_00), $line('Data pipeline setup', '20', 2_000_00, 'HRS')]);
        $this->invoices->receive($company, $august, CarbonImmutable::parse('2026-09-08'), $august->total_paise - 24_000_00, 24_000_00, TdsSection::Professional, $account, PaymentMethod::Bank, 'NEFT N26090812345', $by);

        // An export of services in US dollars under the LUT, paid into the EEFC account at a better
        // rate (an exchange gain), and part of it converted to rupees later.
        $export = $raise($acme, '2026-09-12', [$line('Mobile app — phase 1', '1', 3_600_00)], rate: 83_250_000);
        $this->invoices->receive($company, $export, CarbonImmutable::parse('2026-10-03'), Fx::toPaise(3_600_00, 83_900_000), 0, null, $eefc, PaymentMethod::Bank, 'SWIFT ACME0310', $by, foreignMinor: 3_600_00);
        $this->conversions->convert($company, $eefc, $account, CarbonImmutable::parse('2026-10-20'), 2_000_00, 1_68_200_00, 'FX deal 20/10', $by);

        // Overdue, with a discount given by credit note.
        $october = $raise($northwind, '2026-10-05', [$line('Monthly support — October', '1', 1_50_000_00), $line('Extra reports', '6', 5_000_00)], terms: 15);
        $this->invoices->credit($company, $october, CarbonImmutable::parse('2026-10-20'), 'Discount agreed on extra reports', [$october->lines[1]->id => 10_000_00], $by);

        // Not yet due, to someone without a GSTIN in the same state.
        $raise($rhea, '2026-11-10', [$line('Portfolio website', '1', 25_000_00)]);

        // A draft not yet issued.
        $raise($kiran, '2026-11-14', [$line('Catalogue site — milestone 2', '1', 80_000_00)], issue: false);

        // A sent quote, in dollars.
        $quoteLines = BillingMath::lines($company, BillingMath::supply($company, $acme), [$line('Mobile app — phase 2', '1', 5_400_00)], 84_000_000);
        $quote = $this->quotes->save($company, null, [
            'client_id' => $acme->id, 'supply' => BillingMath::supply($company, $acme)->value, 'place_of_supply' => null, 'category_id' => $category,
            'currency' => 'USD', 'exchange_rate_micro' => 84_000_000, 'foreign_total_minor' => BillingMath::foreignTotal($quoteLines),
            'brought_in_by' => $aarav->id, 'issue_date' => '2026-11-12', 'valid_until' => '2026-12-12', ...BillingMath::totals($quoteLines),
        ], $quoteLines, $by);
        $this->quotes->mark($quote, QuoteStatus::Sent);

        // A monthly retainer, raised from 1 December (not emailed from the demo).
        $retainer = BillingMath::lines($company, BillingMath::supply($company, $northwind), [$line('Monthly support retainer', '1', 60_000_00)]);
        $this->recurring->save($company, null, [
            'client_id' => $northwind->id, 'name' => 'Monthly support retainer', 'frequency' => RecurringFrequency::Monthly->value, 'next_issue_on' => '2026-12-01',
            'category_id' => $category, 'brought_in_by' => $aarav->id, 'auto_send' => false, 'active' => true, 'payment_terms_days' => 30, ...BillingMath::totals($retainer),
        ], $retainer, $by);
    }

    /**
     * Submits an expense and approves it (posting it), as an Admin would.
     *
     * @param  list<PayerInput>  $payers
     * @param  array<string, mixed>|null  $tax
     */
    private function approved(Company $company, User $by, string $description, string $category, CarbonImmutable $date, array $payers, PayerMode $mode, ?int $projectId = null, ?int $amount = null, ?array $tax = null): void
    {
        $expense = $this->submitted($company, $by, $description, $category, $date, $payers, $mode, $projectId, $amount, $tax);
        $this->expenses->approve($company, $expense, $by);
    }

    /**
     * @param  list<PayerInput>  $payers
     * @param  array<string, mixed>|null  $tax  GST and TDS for document_taxes (D162); the amount is then the bill, not what the payers paid
     */
    private function submitted(Company $company, User $by, string $description, string $category, CarbonImmutable $date, array $payers, PayerMode $mode = PayerMode::Full, ?int $projectId = null, ?int $amount = null, ?array $tax = null): Expense
    {
        return $this->expenses->submit($company, new ExpenseData(
            description: $description,
            amountPaise: $amount ?? array_sum(array_map(fn (PayerInput $p) => $p->amountPaise, $payers)),
            spentOn: $date,
            categoryId: $this->category($company, 'expense', $category)->id,
            newCategory: null,
            projectId: $projectId,
            billable: false,
            notes: null,
            mode: $mode,
            payers: $payers,
            tax: $tax,
        ), $by);
    }

    private function fromAccount(MoneyAccount $account, int $amount): PayerInput
    {
        return new PayerInput(PayerType::Company, null, null, $account->id, $amount);
    }

    /** @param array<string, MoneyAccount> $accounts */
    private function accountOf(Partner $partner, array $accounts): MoneyAccount
    {
        return $partner->side_id === null ? $this->chart->companyAccount($partner->company) : collect($accounts)->firstWhere('side_id', $partner->side_id) ?? throw new RuntimeException('No side account.');
    }

    /**
     * A month of timesheets (spec §24): each member's billable hours spread over the weekdays
     * on their usual project (hourly members bill exactly HOURS, so salaries match the books),
     * plus a little non-billable Internal time. `daily` logs a working day's hours instead.
     *
     * @param  Collection<int, Member>  $members
     */
    private function hours(Company $company, Collection $members, CarbonImmutable $from, CarbonImmutable $to, User $by, bool $daily = false): void
    {
        $projects = Project::query()->withoutGlobalScopes()->where('company_id', $company->id)->pluck('id', 'name');
        $days = array_values(array_filter(
            Hours::workingDays($from, Hours::WEEKDAYS),
            fn (CarbonImmutable $d) => $d->lessThanOrEqualTo($to),
        ));
        $rows = [];
        $now = now();

        foreach ($members as $i => $member) {
            $billable = $daily ? 0 : (self::HOURS[$member->name] ?? 150) * 100;
            $parts = $daily ? array_fill(0, count($days), [650, 700, 750, 800][$i % 4]) : Hours::distribute($billable, count($days));

            foreach ($days as $d => $day) {
                $rows[] = [
                    'company_id' => $company->id, 'member_id' => $member->id, 'partner_id' => $member->partner_id,
                    'project_id' => $projects[self::WORKS_ON[$member->name] ?? 'Saarthi portal'], 'date' => $day->toDateString(),
                    'hours_centi' => $parts[$d], 'billable' => true, 'notes' => null, 'created_by' => $by->id,
                    'created_at' => $now, 'updated_at' => $now,
                ];

                // Stand-ups and reviews: an hour of Internal time on Fridays.
                if ($day->isFriday()) {
                    $rows[] = [
                        'company_id' => $company->id, 'member_id' => $member->id, 'partner_id' => $member->partner_id,
                        'project_id' => $projects[Project::INTERNAL], 'date' => $day->toDateString(),
                        'hours_centi' => 100, 'billable' => false, 'notes' => 'Stand-up and review', 'created_by' => $by->id,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            TimeEntry::query()->insert(SealedFields::sealRows(TimeEntry::class, $chunk));
        }
    }

    private function category(Company $company, string $kind, string $name): Category
    {
        return Category::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('kind', $kind)->where('name', $name)->firstOrFail();
    }

    /** @param Collection<string, Side> $sides */
    private function sideOf(Member $member, Collection $sides): string
    {
        $side = $sides->firstWhere('id', $member->partner->side_id);

        return $side === null ? 'Vertex Labs' : $side->name;
    }
}
