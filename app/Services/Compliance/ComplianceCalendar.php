<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Enums\EntityType;
use App\Enums\GstRegistration;
use App\Models\Company;
use App\Models\ComplianceItem;
use Carbon\CarbonImmutable;

/**
 * The compliance calendar (D185): what a company files and pays, and when, from its GST
 * registration, its TAN and its kind of entity. Statutory dates as of FY 2026-27 [VERIFY with
 * the CA; extensions the government announces aren't known here]:
 * - GST, regular: GSTR-1 by the 11th and GSTR-3B (and the tax) by the 20th of the next month;
 *   GSTR-9 by 31 December after the year. Composition: CMP-08 by the 18th after each quarter,
 *   GSTR-4 by 30 April after the year.
 * - TDS (with a TAN): the month's TDS by the 7th of the next month (March's by 30 April);
 *   quarterly returns (24Q/26Q) by 31 July, 31 October, 31 January and 31 May.
 * - Advance tax: 15 June, 15 September, 15 December and 15 March.
 * - Private limited: tax audit by 30 September, income-tax return by 31 October, DIR-3 KYC by
 *   30 September, AOC-4 by 30 October, MGT-7 by 29 November. LLP: Form 11 by 30 May, Form 8
 *   by 30 October, return by 31 October. Partnership firm: return by 31 October (audited).
 *   Proprietorship: return by 31 July.
 * Items are kept per company, so each can be marked done; making them again never duplicates.
 *
 * @phpstan-type Due array{key: string, title: string, authority: string, period: string, due_on: string}
 */
final class ComplianceCalendar
{
    /**
     * Everything due between two dates.
     *
     * @return list<Due>
     */
    public function due(Company $company, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        $add = function (string $key, string $title, string $authority, string $period, CarbonImmutable $due) use (&$out, $from, $to): void {
            if ($due->betweenIncluded($from, $to)) {
                $out[] = ['key' => $key, 'title' => $title, 'authority' => $authority, 'period' => $period, 'due_on' => $due->toDateString()];
            }
        };

        // Months whose returns fall in the window: from a month before the window to its end.
        for ($month = $from->startOfMonth()->subMonths(2); $month->lte($to); $month = $month->addMonth()) {
            $next = $month->addMonth();
            $label = $month->format('M Y');

            if ($company->gst_registration === GstRegistration::Regular) {
                $add('gstr1', 'GSTR-1 (outward supplies)', 'GST', $label, $next->setDay(11));
                $add('gstr3b', 'GSTR-3B and GST payment', 'GST', $label, $next->setDay(20));
            }

            if ($company->tan !== null) {
                $add('tds_payment', 'TDS deposit (challan 281)', 'TDS', $label, $month->month === 3 ? $month->setDay(30)->addMonth() : $next->setDay(7));
            }
        }

        // Quarterly and yearly dates, for every financial year the window touches.
        for ($year = $from->year - 1; $year <= $to->year; $year++) {
            $fy = 'FY '.$year.'-'.str_pad((string) (($year + 1) % 100), 2, '0', STR_PAD_LEFT);
            $date = fn (int $y, int $m, int $d) => CarbonImmutable::create($y, $m, $d)?->startOfDay() ?? CarbonImmutable::today();

            foreach ([[6, 15, '15%'], [9, 15, '45%'], [12, 15, '75%'], [3, 15, '100%']] as [$m, $d, $share]) {
                $add('advance_tax_'.$m, "Advance tax ({$share} of the year’s tax)", 'Income tax', $fy, $date($m === 3 ? $year + 1 : $year, $m, $d));
            }

            if ($company->tan !== null) {
                foreach ([[1, [$year, 7, 31]], [2, [$year, 10, 31]], [3, [$year + 1, 1, 31]], [4, [$year + 1, 5, 31]]] as [$q, [$y, $m, $d]]) {
                    $add('tds_return_q'.$q, 'TDS returns (24Q, 26Q)', 'TDS', "Q{$q} {$fy}", $date($y, $m, $d));
                }
            }

            if ($company->gst_registration === GstRegistration::Regular) {
                $add('gstr9', 'GSTR-9 (annual return)', 'GST', $fy, $date($year + 1, 12, 31));
            }

            if ($company->gst_registration === GstRegistration::Composition) {
                foreach ([[1, [$year, 7, 18]], [2, [$year, 10, 18]], [3, [$year + 1, 1, 18]], [4, [$year + 1, 4, 18]]] as [$q, [$y, $m, $d]]) {
                    $add('cmp08_q'.$q, 'CMP-08 (composition tax)', 'GST', "Q{$q} {$fy}", $date($y, $m, $d));
                }

                $add('gstr4', 'GSTR-4 (composition annual return)', 'GST', $fy, $date($year + 1, 4, 30));
            }

            // Filings for the year just ended, due in the following year.
            $prior = 'FY '.($year - 1).'-'.str_pad((string) ($year % 100), 2, '0', STR_PAD_LEFT);

            if ($company->entity_type === EntityType::PrivateLimited) {
                $add('tax_audit', 'Tax audit report (3CA/3CD)', 'Income tax', $prior, $date($year, 9, 30));
                $add('dir3_kyc', 'DIR-3 KYC for each director', 'ROC', $prior, $date($year, 9, 30));
                $add('aoc4', 'AOC-4 (financial statements)', 'ROC', $prior, $date($year, 10, 30));
                $add('itr', 'Income-tax return (ITR-6)', 'Income tax', $prior, $date($year, 10, 31));
                $add('mgt7', 'MGT-7 (annual return)', 'ROC', $prior, $date($year, 11, 29));
            } elseif ($company->entity_type === EntityType::Llp) {
                $add('llp_form11', 'LLP Form 11 (annual return)', 'ROC', $prior, $date($year, 5, 30));
                $add('llp_form8', 'LLP Form 8 (accounts and solvency)', 'ROC', $prior, $date($year, 10, 30));
                $add('itr', 'Income-tax return (ITR-5)', 'Income tax', $prior, $date($year, 10, 31));
            } elseif ($company->entity_type === EntityType::Partnership) {
                $add('itr', 'Income-tax return (ITR-5)', 'Income tax', $prior, $date($year, 10, 31));
            } elseif ($company->entity_type === EntityType::Proprietorship) {
                $add('itr', 'Income-tax return (ITR-3)', 'Income tax', $prior, $date($year, 7, 31));
            }
        }

        usort($out, fn (array $a, array $b) => $a['due_on'] <=> $b['due_on'] ?: $a['key'] <=> $b['key']);

        return $out;
    }

    /** Makes the items due between two dates, keeping any already there (and whether they're done). */
    public function sync(Company $company, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $existing = ComplianceItem::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereBetween('due_on', [$from->toDateString(), $to->toDateString()])->get()
            ->keyBy(fn (ComplianceItem $i) => $i->key.'|'.$i->period);

        foreach ($this->due($company, $from, $to) as $item) {
            $row = $existing->get($item['key'].'|'.$item['period']);

            if ($row === null) {
                ComplianceItem::query()->create([...$item, 'company_id' => $company->id]);
            } elseif ($row->done_at === null && $row->due_on->toDateString() !== $item['due_on']) {
                $row->update(['due_on' => $item['due_on'], 'title' => $item['title']]);
            }
        }

        // Items that no longer apply (the GST registration or TAN changed) go, unless done.
        $keep = array_map(fn (array $i) => $i['key'].'|'.$i['period'], $this->due($company, $from, $to));
        $existing->reject(fn (ComplianceItem $i) => $i->done_at !== null || in_array($i->key.'|'.$i->period, $keep, true))
            ->each(fn (ComplianceItem $i) => $i->delete());
    }
}
