<?php

declare(strict_types=1);

namespace App\Services\Partners;

use App\Ledger\ChartOfAccounts;
use App\Ledger\FiscalYears;
use App\Ledger\Period;
use App\Ledger\Reports;
use App\Ledger\SettlementCalculator;
use App\Models\Company;
use App\Models\JournalLine;
use App\Models\Partner;
use App\Services\Reports\Exports\Pdf;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A partner's monthly statement (D187): their capital account for the year to the month's
 * end (opening, contributions, drawings, share of profit, closing: the Capital accounts row),
 * what the firm owes them on loans, and in a joint venture where their side stands in the
 * settlement (the Settlements page's figure). Same services as those pages, so they agree.
 *
 * @phpstan-type Statement array{partner: string, company: string, month: string, from: string, to: string, opening: int, contributions: int, drawings: int, profit: int, closing: int, loans: int, side: string|null, settlement: int|null, equityBps: int}
 */
final class PartnerStatements
{
    public function __construct(
        private readonly Reports $reports,
        private readonly SettlementCalculator $settlements,
        private readonly ChartOfAccounts $chart,
        private readonly Pdf $pdf,
    ) {}

    /** @return Statement */
    public function data(Company $company, Partner $partner, CarbonImmutable $month): array
    {
        $end = $month->endOfMonth()->startOfDay();
        $start = FiscalYears::startOf($company, $end);
        $period = Period::between($start, $end);
        $row = collect($this->reports->capitalStatement($company, $period))->firstWhere('partner_id', $partner->id)
            ?? ['opening' => 0, 'contributions' => 0, 'drawings' => 0, 'profit' => 0, 'closing' => 0];

        $loans = -(int) JournalLine::query()->withoutGlobalScope('company')->where('account_id', $this->chart->loansPayable($partner)->id)
            ->whereDate('date', '<=', $end->toDateString())->sum(DB::raw('debit_paise - credit_paise'));

        $settlement = null;
        $side = null;

        if ($company->isJv() && $partner->side_id !== null) {
            $result = $this->settlements->calculate($company, $period);
            $mine = collect($result->sides)->first(fn ($s) => $s->side->id === $partner->side_id);
            $settlement = $mine?->remaining;
            $side = $mine?->side->name;
        }

        return [
            'partner' => $partner->name,
            'company' => $company->legal_name ?? $company->name,
            'month' => $month->format('F Y'),
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'opening' => (int) $row['opening'],
            'contributions' => (int) $row['contributions'],
            'drawings' => (int) $row['drawings'],
            'profit' => (int) $row['profit'],
            'closing' => (int) $row['closing'],
            'loans' => $loans,
            'side' => $side,
            'settlement' => $settlement,
            'equityBps' => $partner->equity_bps,
        ];
    }

    public function render(Company $company, Partner $partner, CarbonImmutable $month): string
    {
        $data = $this->data($company, $partner, $month);
        $m = fn (int $paise) => Pdf::money($paise);

        return $this->pdf->render('exports.partner-statement', [
            'statement' => $data,
            'money' => $m,
            'company' => $company->name,
            'logo' => Pdf::logo($company),
            'kicker' => 'Partner statement',
            'title' => $partner->name,
            'meta' => $data['month'].' · '.CarbonImmutable::parse($data['from'])->format('j M Y').' – '.CarbonImmutable::parse($data['to'])->format('j M Y'),
        ]);
    }

    public static function filename(Partner $partner, CarbonImmutable $month): string
    {
        return str($partner->name)->slug().'-statement-'.$month->format('Y-m').'.pdf';
    }

    /** "₹12,34,567" for mail text. */
    public static function money(int $paise): string
    {
        return Money::format($paise);
    }
}
