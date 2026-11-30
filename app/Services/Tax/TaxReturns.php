<?php

declare(strict_types=1);

namespace App\Services\Tax;

use App\Enums\ExpenseStatus;
use App\Enums\GstSupply;
use App\Models\BillingLine;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\DocumentTax;
use App\Models\Expense;
use App\Models\GstPayment;
use App\Models\Income;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\SalaryRun;
use App\Models\TdsChallan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use LogicException;

/**
 * The monthly tax summaries a CA files from (D164): GSTR-1 (outward supplies), GSTR-3B (the
 * summary return with input credit and payment) and TDS (deducted, deposited, owed; and TDS
 * clients deducted from us). Built from `document_taxes` beside each income and approved
 * expense, salary runs, GST payments and TDS challans, so they agree with the tax accounts:
 * the tie tests check it. Figures are for review and filing by hand or by the CA; they are
 * not a GSTN upload file. [VERIFY] table layout with the CA. Invoices and credit notes (D166, D169)
 * count from their issue dates, line by line.
 *
 * @phpstan-type Outward array{date: string, invoiceNo: string|null, party: string, gstin: string|null, state: string|null, supply: GstSupply, rate: int, hsn: string|null, taxable: int, igst: int, cgst: int, sgst: int, credit: bool, against: string|null, firstOfDocument: bool, exportType: 'WPAY'|'WOPAY'|null}
 */
final class TaxReturns
{
    /**
     * @return array{b2b: list<array<string, mixed>>, b2c: list<array<string, mixed>>, exports: list<array<string, mixed>>, credits: list<array<string, mixed>>, hsn: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function gstr1(Company $company, CarbonImmutable $month): array
    {
        $b2b = [];
        $b2c = [];
        $exports = [];
        $credits = [];
        $hsn = [];

        foreach ($this->outward($company, $month) as $row) {
            $sign = $row['credit'] ? -1 : 1;
            $line = [
                'date' => $row['date'],
                'invoiceNo' => $row['invoiceNo'],
                'party' => $row['party'],
                'gstin' => $row['gstin'],
                'state' => $row['state'],
                'stateName' => GstStates::name($row['state']),
                'ratePct' => $row['rate'] / 100,
                'taxable' => $row['taxable'],
                'igst' => $row['igst'],
                'cgst' => $row['cgst'],
                'sgst' => $row['sgst'],
            ];

            // One row per document and rate, as GSTR-1 lists them.
            $key = $row['invoiceNo'].'|'.$row['date'].'|'.$row['party'].'|'.$row['rate'];

            if ($row['credit']) {
                $credits[$key] = isset($credits[$key]) ? $this->add($credits[$key], $line) : [...$line, 'against' => $row['against'], 'registered' => $row['gstin'] !== null];
            } elseif ($row['supply'] === GstSupply::Export) {
                $exports[$key] = isset($exports[$key]) ? $this->add($exports[$key], $line) : [...$line, 'type' => $row['exportType']];
            } elseif ($row['gstin'] !== null) {
                $b2b[$key] = isset($b2b[$key]) ? $this->add($b2b[$key], $line) : $line;
            } else {
                $bk = ($row['state'] ?? '').'|'.$row['rate'];
                $b2c[$bk] = $this->add($b2c[$bk] ?? ['state' => $row['state'], 'stateName' => GstStates::name($row['state']), 'ratePct' => $row['rate'] / 100, 'taxable' => 0, 'igst' => 0, 'cgst' => 0, 'sgst' => 0], $line);
            }

            $code = $row['hsn'] ?? '—';
            $hsn[$code] ??= ['code' => $code, 'description' => TaxOptions::CODES[$code] ?? null, 'documents' => 0, 'taxable' => 0, 'igst' => 0, 'cgst' => 0, 'sgst' => 0];
            $hsn[$code]['documents'] += $row['firstOfDocument'] ? 1 : 0;
            foreach (['taxable', 'igst', 'cgst', 'sgst'] as $k) {
                $hsn[$code][$k] += $sign * $line[$k];
            }
        }

        ksort($b2c);
        ksort($hsn);
        $credits = array_values($credits);
        $totals = $this->sum([...array_values($b2b), ...array_values($b2c), ...array_values($exports)]);
        $credited = $this->sum($credits);
        $net = [];

        foreach ($totals as $k => $v) {
            $net[$k] = $v - $credited[$k];
        }

        return [
            'b2b' => array_values($b2b),
            'b2c' => array_values($b2c),
            'exports' => array_values($exports),
            'credits' => $credits,
            'hsn' => array_values($hsn),
            // Net of credit notes, as the liability is (and as the output tax accounts move).
            'totals' => $net,
        ];
    }

    /** @return array<string, mixed> */
    public function gstr3b(Company $company, CarbonImmutable $month): array
    {
        $outward = $this->outward($company, $month);
        $inward = $this->inward($company, $month);

        // 3.1 is reported net of credit notes on the same kind of supply.
        $net = fn (bool $export): array => $this->net(array_values(array_filter($outward, fn (array $r) => ($r['supply'] === GstSupply::Export) === $export)));
        $rcm = $inward->filter(fn (DocumentTax $t) => $t->reverse_charge);
        $import = $rcm->filter(fn (DocumentTax $t) => $t->itc && $t->supply === GstSupply::Import);
        $otherItc = $inward->filter(fn (DocumentTax $t) => $t->itc && ! $t->reverse_charge);
        $ineligible = $inward->filter(fn (DocumentTax $t) => ! $t->itc && $t->gstPaise() > 0);

        $payment = GstPayment::query()->withoutGlobalScopes()->where('company_id', $company->id)
            ->where('period', $month->startOfMonth()->toDateString())->latest('id')->first();

        $itcAvailable = $this->figures($import->merge($otherItc));

        return [
            'outwardTaxable' => $net(false),
            'zeroRated' => $net(true),
            'inwardRcm' => $this->figures($rcm),
            'itcImport' => $this->figures($import),
            'itcRcmOther' => $this->figures($rcm->filter(fn (DocumentTax $t) => $t->itc && $t->supply !== GstSupply::Import)),
            'itcOther' => $this->figures($otherItc),
            'itcIneligible' => $this->figures($ineligible),
            'itcNet' => $itcAvailable,
            'payment' => $payment === null ? null : [
                'paidOn' => $payment->paid_on->toDateString(),
                'reference' => $payment->reference,
                'cashPaise' => $payment->cash_paise,
                'working' => $payment->working(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function tds(Company $company, CarbonImmutable $month, TaxPayments $payments): array
    {
        $start = $month->startOfMonth();
        $end = $start->endOfMonth()->startOfDay();
        $sections = [];
        $deductees = [];

        foreach ($this->inward($company, $month, withExpense: true) as [$tax, $expense]) {
            if ($tax->tds_section === null || $tax->tds_paise === 0) {
                continue;
            }

            $code = $tax->tds_section->code();
            $sections[$code] ??= ['section' => $code, 'deducted' => 0, 'deposited' => 0];
            $sections[$code]['deducted'] += $tax->tds_paise;
            $deductees[] = [
                'date' => $expense->spent_on->toDateString(),
                'party' => $expense->description,
                'pan' => self::maskPan($tax->deductee_pan),
                'section' => $tax->tds_section->label(),
                'taxable' => $tax->taxable_paise,
                'tds' => $tax->tds_paise,
            ];
        }

        $salaryTds = (int) SalaryRun::query()->withoutGlobalScopes()->where('company_id', $company->id)
            ->where('month', $start->toDateString())->whereNotNull('journal_entry_id')->sum('tds_paise');

        // Bills never use 192, so salary TDS starts its own row.
        if ($salaryTds > 0) {
            $sections['192'] = ['section' => '192', 'deducted' => $salaryTds, 'deposited' => 0];
        }

        foreach (TdsChallan::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('period', $start->toDateString())->get() as $challan) {
            $sections[$challan->section] ??= ['section' => $challan->section, 'deducted' => 0, 'deposited' => 0];
            $sections[$challan->section]['deposited'] += $challan->amount_paise;
        }

        $owed = $payments->balances($company, $end)['tdsPayable'];

        foreach (array_keys($owed) as $code) {
            $sections[$code] ??= ['section' => $code, 'deducted' => 0, 'deposited' => 0];
        }

        foreach ($sections as $code => $row) {
            $sections[$code]['owed'] = $owed[$code] ?? 0;
        }

        ksort($sections);

        // TDS clients held back: on taxed income booked in the month, and on invoice receipts (D169).
        $receivable = [];
        $monthEnd = $start->endOfMonth();

        foreach (Income::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereBetween('received_on', [$start->toDateString(), $monthEnd->toDateString()])
            ->with('tax')->whereHas('tax', fn ($q) => $q->where('tds_paise', '>', 0))->orderBy('received_on')->orderBy('id')->get() as $income) {
            $tax = $income->tax ?? throw new LogicException('tax');
            $receivable[] = ['date' => $income->received_on->toDateString(), 'party' => $income->source, 'section' => $tax->tds_section?->label(), 'taxable' => $tax->taxable_paise, 'tds' => $tax->tds_paise];
        }

        foreach (InvoicePayment::query()->withoutGlobalScope('company')->where('company_id', $company->id)->where('tds_paise', '>', 0)
            ->whereBetween('received_on', [$start->toDateString(), $monthEnd->toDateString()])
            ->with(['invoice' => fn ($q) => $q->withoutGlobalScope('company')->with(['client' => fn ($c) => $c->withoutGlobalScope('company')])])
            ->orderBy('received_on')->orderBy('id')->get() as $payment) {
            $receivable[] = ['date' => $payment->received_on->toDateString(), 'party' => $payment->invoice->client->billingName().' ('.$payment->invoice->number.')',
                'section' => $payment->tds_section?->label(), 'taxable' => $payment->invoice->subtotal_paise, 'tds' => $payment->tds_paise];
        }

        return [
            'sections' => array_values(array_filter($sections, fn (array $r) => $r['deducted'] !== 0 || $r['deposited'] !== 0 || $r['owed'] !== 0)),
            'deductees' => $deductees,
            'receivable' => $receivable,
            'challans' => TdsChallan::query()->withoutGlobalScopes()->where('company_id', $company->id)->where('period', $start->toDateString())
                ->orderBy('paid_on')->get()->map(fn (TdsChallan $c) => [
                    'id' => $c->id, 'section' => $c->section, 'amount' => $c->amount_paise, 'paidOn' => $c->paid_on->toDateString(),
                    'bsr' => $c->bsr_code, 'challan' => $c->challan_no,
                ])->all(),
        ];
    }

    public static function maskPan(?string $pan): ?string
    {
        return $pan === null ? null : substr($pan, 0, 5).'****'.substr($pan, -1);
    }

    /**
     * Outward supplies in the month, one row per taxed income (by invoice date, or date received)
     * and per line of each invoice issued and credit note raised in it (D166, D169).
     *
     * @return list<Outward>
     */
    private function outward(Company $company, CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $start->endOfMonth();
        $rows = [];

        $incomes = Income::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->with('tax')->whereHas('tax')
            ->whereBetween('received_on', [$start->subMonths(3)->toDateString(), $end->addMonths(3)->toDateString()])
            ->orderBy('received_on')->orderBy('id')->get();

        foreach ($incomes as $income) {
            $tax = $income->tax ?? throw new LogicException('tax');
            $date = $tax->invoice_date ?? $income->received_on;

            if (! $date->betweenIncluded($start, $end)) {
                continue;
            }

            $rows[] = [
                'date' => $date->toDateString(), 'invoiceNo' => $tax->invoice_no, 'party' => $income->source, 'gstin' => $tax->party_gstin,
                'state' => $tax->party_state, 'supply' => $tax->supply ?? GstSupply::Intra, 'rate' => $tax->rate_bps, 'hsn' => $tax->hsn_sac,
                'taxable' => $tax->taxable_paise, 'igst' => $tax->igst_paise, 'cgst' => $tax->cgst_paise, 'sgst' => $tax->sgst_paise,
                'credit' => false, 'against' => null, 'firstOfDocument' => true,
                'exportType' => $tax->supply === GstSupply::Export ? ($tax->igst_paise > 0 ? 'WPAY' : 'WOPAY') : null,
            ];
        }

        $invoices = Invoice::query()->withoutGlobalScope('company')->where('company_id', $company->id)->where('status', 'issued')
            ->whereBetween('issue_date', [$start->toDateString(), $end->toDateString()])
            ->with(['client' => fn ($q) => $q->withoutGlobalScope('company'), 'lines' => fn ($q) => $q->withoutGlobalScope('company')])
            ->orderBy('issue_date')->orderBy('id')->get();

        foreach ($invoices as $invoice) {
            foreach ($invoice->lines->values() as $i => $line) {
                $rows[] = $this->documentRow($invoice, $line, $invoice->issue_date, (string) $invoice->number, false, null, $i === 0);
            }
        }

        $notes = CreditNote::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereBetween('issued_on', [$start->toDateString(), $end->toDateString()])
            ->with(['invoice' => fn ($q) => $q->withoutGlobalScope('company')->with(['client' => fn ($c) => $c->withoutGlobalScope('company')]), 'lines' => fn ($q) => $q->withoutGlobalScope('company')])
            ->orderBy('issued_on')->orderBy('id')->get();

        foreach ($notes as $note) {
            foreach ($note->lines->values() as $i => $line) {
                $rows[] = $this->documentRow($note->invoice, $line, $note->issued_on, $note->number, true, $note->invoice->number, $i === 0);
            }
        }

        return $rows;
    }

    /** @return Outward */
    private function documentRow(Invoice $invoice, BillingLine $line, CarbonImmutable $date, string $number, bool $credit, ?string $against, bool $first): array
    {
        return [
            'date' => $date->toDateString(), 'invoiceNo' => $number, 'party' => $invoice->client->billingName(), 'gstin' => $invoice->client->gstin,
            'state' => $invoice->place_of_supply, 'supply' => $invoice->supplyKind(), 'rate' => $line->rate_bps, 'hsn' => $line->hsn_sac,
            'taxable' => $line->taxable_paise, 'igst' => $line->igst_paise, 'cgst' => $line->cgst_paise, 'sgst' => $line->sgst_paise,
            'credit' => $credit, 'against' => $against, 'firstOfDocument' => $first,
            'exportType' => $invoice->supplyKind() === GstSupply::Export ? ($invoice->export_option === 'igst' ? 'WPAY' : 'WOPAY') : null,
        ];
    }

    /**
     * @param  list<Outward>  $rows
     * @return array{taxable: int, igst: int, cgst: int, sgst: int}
     */
    private function net(array $rows): array
    {
        $out = ['taxable' => 0, 'igst' => 0, 'cgst' => 0, 'sgst' => 0];

        foreach ($rows as $row) {
            $sign = $row['credit'] ? -1 : 1;
            $out['taxable'] += $sign * $row['taxable'];
            $out['igst'] += $sign * $row['igst'];
            $out['cgst'] += $sign * $row['cgst'];
            $out['sgst'] += $sign * $row['sgst'];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $into
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function add(array $into, array $line): array
    {
        foreach (['taxable', 'igst', 'cgst', 'sgst'] as $k) {
            $into[$k] = (is_int($into[$k]) ? $into[$k] : 0) + (is_int($line[$k]) ? $line[$k] : 0);
        }

        return $into;
    }

    /**
     * Approved expenses with tax, booked in the month.
     *
     * @return ($withExpense is true ? Collection<int, array{0: DocumentTax, 1: Expense}> : Collection<int, DocumentTax>)
     */
    private function inward(Company $company, CarbonImmutable $month, bool $withExpense = false): Collection
    {
        $start = $month->startOfMonth();
        $expenses = Expense::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->where('status', ExpenseStatus::Approved->value)->whereNotNull('journal_entry_id')
            ->whereBetween('spent_on', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->with('tax')->whereHas('tax')->orderBy('spent_on')->orderBy('id')->get();

        return $withExpense
            ? $expenses->map(fn (Expense $e) => [$e->tax ?? throw new LogicException('tax'), $e])->values()
            : $expenses->map(fn (Expense $e) => $e->tax ?? throw new LogicException('tax'))->values();
    }

    /**
     * @param  Collection<int, DocumentTax>  $taxes
     * @return array{taxable: int, igst: int, cgst: int, sgst: int}
     */
    private function figures(Collection $taxes): array
    {
        return [
            'taxable' => (int) $taxes->sum('taxable_paise'),
            'igst' => (int) $taxes->sum('igst_paise'),
            'cgst' => (int) $taxes->sum('cgst_paise'),
            'sgst' => (int) $taxes->sum('sgst_paise'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private function sum(array $rows): array
    {
        $totals = ['taxable' => 0, 'igst' => 0, 'cgst' => 0, 'sgst' => 0];

        foreach ($rows as $row) {
            foreach (array_keys($totals) as $k) {
                $totals[$k] += (int) $row[$k];
            }
        }

        return $totals;
    }
}
