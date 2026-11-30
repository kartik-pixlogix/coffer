<?php

declare(strict_types=1);

namespace App\Services\Accountant;

use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Services\Reports\Exports\ProfitAndLossExport;
use App\Services\Reports\Exports\StatementExport;
use App\Services\Reports\Exports\Xlsx;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\StatementDate;
use App\Services\Tax\TaxPayments;
use App\Services\Tax\TaxReturns;
use App\Support\Csv;
use Carbon\CarbonImmutable;
use RuntimeException;
use ZipArchive;

/**
 * The year-end pack (D183): one ZIP for the accountant with the year's trial balance, Schedule
 * III balance sheet and the profit and loss (PDF and Excel), every ledger, the journal, the
 * monthly GST and TDS summary, the audit trail, and the Tally file, plus a README of what's in
 * it. Built from the same figures as the pages, so it always agrees with them.
 */
final class YearEndPack
{
    public function __construct(
        private readonly StatementExport $statements,
        private readonly ProfitAndLossExport $profitAndLoss,
        private readonly BooksExport $books,
        private readonly TallyExport $tally,
        private readonly TaxReturns $returns,
        private readonly TaxPayments $payments,
        private readonly Xlsx $xlsx,
    ) {}

    /** @return string path of a temp .zip the caller removes */
    public function build(Company $company, FiscalYear $year): string
    {
        $from = CarbonImmutable::instance($year->starts_on)->startOfDay();
        $to = CarbonImmutable::instance($year->ends_on)->startOfDay();
        $asOf = $to->min(CarbonImmutable::today());
        $date = StatementDate::fromQuery($company, ['fy' => $from->year, 'asof' => $asOf->toDateString()]);
        $period = ReportPeriod::fromQuery($company, ['period' => 'fy', 'fy' => $from->year]);
        $slug = str($year->label)->slug()->toString();

        $path = (string) tempnam(sys_get_temp_dir(), 'coffer-pack-');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The year-end pack couldn’t be written.');
        }

        $temps = [];
        $add = function (string $name, string $file) use ($zip, &$temps): void {
            $zip->addFile($file, $name);
            $temps[] = $file;
        };

        $zip->addFromString("{$slug}-trial-balance.pdf", $this->statements->pdf($company, $date, 'trial-balance'));
        $add("{$slug}-trial-balance.xlsx", $this->statements->xlsx($company, $date, 'trial-balance'));
        $zip->addFromString("{$slug}-balance-sheet-schedule-iii.pdf", $this->statements->pdf($company, $date, 'balance-sheet', true));
        $add("{$slug}-balance-sheet-schedule-iii.xlsx", $this->statements->xlsx($company, $date, 'balance-sheet', true));
        $zip->addFromString("{$slug}-profit-and-loss.pdf", $this->profitAndLoss->pdf($company, $period));
        $add("{$slug}-profit-and-loss.xlsx", $this->profitAndLoss->xlsx($company, $period));
        $add("{$slug}-ledgers.xlsx", $this->books->ledgersXlsx($company, $from, $asOf));
        $zip->addFromString("{$slug}-journal.csv", $this->books->journalCsv($company, $from, $asOf));
        $add("{$slug}-gst-tds-summary.xlsx", $this->taxSummary($company, $from, $asOf));
        $zip->addFromString("{$slug}-audit-trail.csv", $this->auditCsv($company, $from, $asOf));
        $zip->addFromString("{$slug}-tally.xml", $this->tally->xml($company, $from, $asOf));
        $zip->addFromString('README.txt', $this->readme($company, $year, $asOf));
        $zip->close();

        foreach ($temps as $file) {
            @unlink($file);
        }

        return $path;
    }

    /** @return string path of a temp .xlsx: GST and TDS month by month */
    private function taxSummary(Company $company, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $m = Xlsx::money(...);
        $rows = [];

        for ($month = $from->startOfMonth(); $month->lte($to); $month = $month->addMonth()) {
            $one = $this->returns->gstr1($company, $month)['totals'];
            $three = $this->returns->gstr3b($company, $month);
            $tds = $this->returns->tds($company, $month, $this->payments);
            $rows[] = [
                $month->format('M Y'),
                $m((int) $one['taxable']), $m((int) $one['igst']), $m((int) $one['cgst']), $m((int) $one['sgst']),
                $m((int) ($three['itcNet']['igst'] ?? 0) + (int) ($three['itcNet']['cgst'] ?? 0) + (int) ($three['itcNet']['sgst'] ?? 0)),
                $m((int) ($three['payment']['cashPaise'] ?? 0)),
                $m((int) array_sum(array_column($tds['sections'], 'deducted'))),
                $m((int) array_sum(array_column($tds['sections'], 'deposited'))),
            ];
        }

        return $this->xlsx->write([[
            'name' => 'GST and TDS',
            'header' => ['Month', 'Outward taxable', 'IGST', 'CGST', 'SGST', 'Input credit (net)', 'GST paid in cash', 'TDS deducted', 'TDS deposited'],
            'rows' => $rows,
        ]]);
    }

    private function auditCsv(Company $company, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $out = fopen('php://temp', 'r+') ?: throw new RuntimeException('temp');
        Csv::put($out, ['#', 'When (UTC)', 'Who', 'Action', 'What', 'Voucher']);

        AuditEvent::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereBetween('occurred_at', [$from->startOfDay(), $to->endOfDay()])
            ->with('user:id,name')->orderBy('seq')
            ->lazy(500)->each(function (AuditEvent $e) use ($out): void {
                Csv::put($out, [$e->seq, $e->occurred_at->toIso8601String(), $e->user->name ?? ucfirst($e->actor), $e->action, (string) $e->subject_label, (string) ($e->voucher_no ?? '')]);
            });

        rewind($out);

        return (string) stream_get_contents($out);
    }

    private function readme(Company $company, FiscalYear $year, CarbonImmutable $asOf): string
    {
        return implode("\n", [
            ($company->legal_name ?? $company->name).' — year-end pack for '.$year->label,
            'Figures up to '.$asOf->format('j M Y').($year->closed_at !== null ? ' (year closed)' : ' (year still open: figures can change)').'.',
            '',
            'trial-balance (PDF, Excel)          Opening, debits, credits and closing for every account',
            'balance-sheet-schedule-iii          The balance sheet in the Schedule III layout, with notes',
            'profit-and-loss                     Income, expenses and each partner\'s share of profit',
            'ledgers.xlsx                        Every account: opening, each line and the running balance',
            'journal.csv                         Every voucher, one row per line',
            'gst-tds-summary.xlsx                GSTR-1 and GSTR-3B figures and TDS, month by month',
            'audit-trail.csv                     Every change and export, in order',
            'tally.xml                           Ledgers and vouchers in Tally\'s import format',
            '',
            'Generated by Coffer on '.CarbonImmutable::now()->format('j M Y, H:i').'. Amounts in rupees.',
        ]);
    }
}
