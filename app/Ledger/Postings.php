<?php

declare(strict_types=1);

namespace App\Ledger;

use App\Enums\AccountRole;
use App\Enums\CategoryKind;
use App\Enums\Currency;
use App\Enums\JournalType;
use App\Enums\TdsSection;
use App\Ledger\Exceptions\LedgerException;
use App\Models\Account;
use App\Models\Category;
use App\Models\Client;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Member;
use App\Models\MoneyAccount;
use App\Models\Partner;
use App\Models\Side;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * One method per row of spec §4.2. Each builds the lines with the dimensions that
 * attribution (§4.4) and settlements (§13) read, and posts through LedgerPoster.
 *
 * Dimension rules:
 * - Holdings lines (money accounts, partner current, reimbursements payable) carry the
 *   side that holds the money; the company account carries none.
 * - Income lines carry the partner who brought the money in.
 * - Expense lines carry who the cost is attributed to: the paying partner, the paying
 *   member and their partner, or (paid from a side account by the company) the side.
 */
final class Postings
{
    public function __construct(
        private readonly ChartOfAccounts $chart,
        private readonly LedgerPoster $poster,
    ) {}

    /**
     * Income received into money account M: Dr M, Cr Income:category. With tax (D161), `$amount`
     * is what was received; the income is the taxable value, GST charged is owed as output
     * tax and TDS the client held back is claimed as TDS receivable.
     */
    public function incomeToAccount(Company $company, CarbonImmutable $date, int $amount, Category $category, MoneyAccount $into, ?Partner $broughtBy = null, ?int $projectId = null, ?string $memo = null, ?Model $source = null, ?User $by = null, ?IncomeTax $tax = null): JournalEntry
    {
        $this->assertKind($category, CategoryKind::Income);

        return $this->post($company, $date, JournalType::Income, [
            LineData::debit($this->chart->money($into), $amount, sideId: $into->side_id, projectId: $projectId),
            ...$this->incomeLines($company, $amount, $category, $broughtBy, $projectId, $tax),
        ], $memo, $source, $by);
    }

    /** Income received personally by partner P: Dr Partner current P, Cr Income:category. */
    public function incomeToPartner(Company $company, CarbonImmutable $date, int $amount, Category $category, Partner $receivedBy, ?Partner $broughtBy = null, ?int $projectId = null, ?string $memo = null, ?Model $source = null, ?User $by = null, ?IncomeTax $tax = null): JournalEntry
    {
        $this->assertKind($category, CategoryKind::Income);
        $broughtBy ??= $receivedBy;

        return $this->post($company, $date, JournalType::Income, [
            LineData::debit($this->chart->partnerCurrent($receivedBy), $amount, partnerId: $receivedBy->id, sideId: $receivedBy->side_id, projectId: $projectId),
            ...$this->incomeLines($company, $amount, $category, $broughtBy, $projectId, $tax),
        ], $memo, $source, $by);
    }

    /**
     * An approved expense, one pair of lines per payer (spec §4.2, §10):
     * from money account M → Cr M; partner's personal card → Cr Partner current;
     * member's personal card → Cr Reimbursements payable.
     *
     * With tax (D161) the payers pay the bill less TDS; the cost (taxable value, plus GST that
     * can't be claimed) is shared over the payer lines by what each paid, so attribution keeps
     * its dimensions, while input tax, reverse-charge GST and TDS payable go on company-level
     * tax accounts with no side or partner: they belong to the whole firm (and pool across a
     * JV's sides in settlements).
     *
     * @param  list<PayerLine>  $payers
     */
    public function expense(Company $company, CarbonImmutable $date, Category $category, array $payers, ?int $projectId = null, ?string $memo = null, ?Model $source = null, ?User $by = null, JournalType $type = JournalType::Expense, ?ExpenseTax $tax = null): JournalEntry
    {
        $this->assertKind($category, CategoryKind::Expense);

        if ($payers === []) {
            throw new LedgerException('An expense needs at least one payer.');
        }

        $expense = $this->chart->expense($category);
        $paid = array_sum(array_map(fn (PayerLine $p) => $p->amount, $payers));

        if ($tax !== null && $paid !== $tax->payable()) {
            throw new LedgerException('The payers must add up to the bill less TDS ('.Money::format($tax->payable()).').');
        }

        $costs = $tax === null
            ? array_map(fn (PayerLine $p) => $p->amount, $payers)
            : Rounding::largestRemainder($tax->cost(), array_map(fn (PayerLine $p) => $p->amount, $payers));
        $lines = [];

        foreach ($payers as $i => $payer) {
            [$partnerId, $sideId, $memberId] = $this->attribution($payer);
            $lines[] = LineData::debit($expense, $costs[$i], $partnerId, $sideId, $memberId, $projectId);
            $lines[] = $this->paymentLine($payer);
        }

        if ($tax !== null) {
            foreach ($tax->heads() as $head => $amount) {
                if ($tax->itc) {
                    $lines[] = LineData::debit($this->chart->gstInput($company, $head), $amount);
                }

                if ($tax->reverseCharge) {
                    $lines[] = LineData::credit($this->chart->rcmPayable($company, $head), $amount);
                }
            }

            if ($tax->tds > 0) {
                $lines[] = LineData::credit($this->chart->tdsPayable($company, ($tax->tdsSection ?? throw new LedgerException('TDS needs a section.'))->code()), $tax->tds);
            }
        }

        return $this->post($company, $date, $type, $lines, $memo, $source, $by);
    }

    /** Reimbursement paid out from M to a partner or member who paid personally. */
    public function reimbursement(Company $company, CarbonImmutable $date, int $amount, Partner|Member $to, MoneyAccount $from, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        $owed = $to instanceof Partner
            ? LineData::debit($this->chart->partnerCurrent($to), $amount, partnerId: $to->id, sideId: $to->side_id)
            : LineData::debit($this->chart->reimbursementsPayable($to), $amount, partnerId: $to->partner_id, sideId: $this->memberSide($to), memberId: $to->id);

        return $this->post($company, $date, JournalType::Reimbursement, [
            $owed,
            LineData::credit($this->chart->money($from), $amount, sideId: $from->side_id),
        ], $memo ?? 'Reimbursement — '.$to->name, $source, $by);
    }

    /**
     * Salary for member m for a month (spec §8.3): Expense:Salary, paid from m's partner's
     * account (their side's account in a JV, the company account in a Single company).
     */
    public function salary(Company $company, Member $member, int $amount, CarbonImmutable $monthEnd, ?Model $source = null, ?User $by = null, int $tds = 0, ?TdsSection $section = null): JournalEntry
    {
        $partner = $member->partner()->withoutGlobalScopes()->firstOrFail();
        $from = $this->chart->payingAccountFor($partner);

        return $this->expense(
            $company,
            $monthEnd,
            $this->chart->salaryCategory($company),
            [PayerLine::member($amount - $tds, $member, $from)],
            memo: 'Salary — '.$member->name.' — '.$monthEnd->format('Y-m'),
            source: $source,
            by: $by,
            type: JournalType::Salary,
            // TDS on salary (D161): the member is paid the net; the TDS is owed to the government.
            tax: $tds > 0 ? new ExpenseTax($amount, tdsSection: $section ?? TdsSection::Salary, tds: $tds) : null,
        );
    }

    /** Capital contribution by P into M: Dr M, Cr Capital P. */
    public function contribution(Company $company, CarbonImmutable $date, Partner $partner, int $amount, MoneyAccount $into, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::Contribution, [
            LineData::debit($this->chart->money($into), $amount, sideId: $into->side_id),
            LineData::credit($this->chart->capital($partner), $amount, partnerId: $partner->id, sideId: $partner->side_id),
        ], $memo, $source, $by);
    }

    /** Drawing by P from M: Dr Capital P, Cr M. */
    public function drawing(Company $company, CarbonImmutable $date, Partner $partner, int $amount, MoneyAccount $from, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::Drawing, [
            LineData::debit($this->chart->capital($partner), $amount, partnerId: $partner->id, sideId: $partner->side_id),
            LineData::credit($this->chart->money($from), $amount, sideId: $from->side_id),
        ], $memo, $source, $by);
    }

    /** Loan from partner P into M: Dr M, Cr Loans payable P. */
    public function loan(Company $company, CarbonImmutable $date, Partner $partner, int $amount, MoneyAccount $into, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::Loan, [
            LineData::debit($this->chart->money($into), $amount, sideId: $into->side_id),
            LineData::credit($this->chart->loansPayable($partner), $amount, partnerId: $partner->id, sideId: $partner->side_id),
        ], $memo, $source, $by);
    }

    /** Loan repayment to P from M: Dr Loans payable P, Cr M. */
    public function repayment(Company $company, CarbonImmutable $date, Partner $partner, int $amount, MoneyAccount $from, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::Repayment, [
            LineData::debit($this->chart->loansPayable($partner), $amount, partnerId: $partner->id, sideId: $partner->side_id),
            LineData::credit($this->chart->money($from), $amount, sideId: $from->side_id),
        ], $memo, $source, $by);
    }

    /** Turn what the company owes P for personal-card spending into a loan (spec §12). */
    public function convertToLoan(Company $company, CarbonImmutable $date, Partner $partner, int $amount, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::LoanConversion, [
            LineData::debit($this->chart->partnerCurrent($partner), $amount, partnerId: $partner->id, sideId: $partner->side_id),
            LineData::credit($this->chart->loansPayable($partner), $amount, partnerId: $partner->id, sideId: $partner->side_id),
        ], $memo ?? 'Personal-card balance converted to a loan', $source, $by);
    }

    /** Settlement transfer from side A to side B (spec §13): Dr B's account, Cr A's account. */
    public function settlementTransfer(Company $company, CarbonImmutable $date, Side $from, Side $to, int $amount, ?string $reference = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        if ($from->id === $to->id) {
            throw new LedgerException('Choose two different sides.');
        }

        return $this->post($company, $date, JournalType::Settlement, [
            LineData::debit($this->chart->money($this->chart->sideAccount($to)), $amount, sideId: $to->id),
            LineData::credit($this->chart->money($this->chart->sideAccount($from)), $amount, sideId: $from->id),
        ], $reference ? "Settlement {$from->name} → {$to->name} ({$reference})" : "Settlement {$from->name} → {$to->name}", $source, $by);
    }

    /**
     * GST paid for a period after set-off (D163): output and reverse-charge GST cleared, the
     * input credit used taken off, the rest paid from M. Tax lines carry no side.
     *
     * @param  array<string, int>  $output  output GST cleared per head
     * @param  array<string, int>  $rcm  reverse-charge GST cleared per head
     * @param  array<string, int>  $creditUsed  input credit used per head
     */
    public function gstPayment(Company $company, CarbonImmutable $date, array $output, array $rcm, array $creditUsed, int $cash, MoneyAccount $from, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        $lines = [];

        foreach (['igst', 'cgst', 'sgst'] as $head) {
            if (($output[$head] ?? 0) > 0) {
                $lines[] = LineData::debit($this->chart->gstOutput($company, $head), $output[$head]);
            }

            if (($rcm[$head] ?? 0) > 0) {
                $lines[] = LineData::debit($this->chart->rcmPayable($company, $head), $rcm[$head]);
            }

            if (($creditUsed[$head] ?? 0) > 0) {
                $lines[] = LineData::credit($this->chart->gstInput($company, $head), $creditUsed[$head]);
            }
        }

        if ($cash > 0) {
            $lines[] = LineData::credit($this->chart->money($from), $cash, sideId: $from->side_id);
        }

        if ($lines === []) {
            throw new LedgerException('There’s no GST to pay or set off for this period.');
        }

        return $this->post($company, $date, JournalType::GstPayment, $lines, $memo, $source, $by);
    }

    /** TDS deposited by challan (D163): Dr TDS payable (section), Cr M. */
    public function tdsChallan(Company $company, CarbonImmutable $date, string $section, int $amount, MoneyAccount $from, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::TdsChallan, [
            LineData::debit($this->chart->tdsPayable($company, $section), $amount),
            LineData::credit($this->chart->money($from), $amount, sideId: $from->side_id),
        ], $memo ?? "TDS {$section} deposited", $source, $by);
    }

    /**
     * A sales invoice issued (D166): Dr the client's receivable for the total, Cr income at the
     * taxable value (with who brought it in, as income is) and GST output per head. The
     * receivable and tax lines carry no side or partner: until it's paid nobody holds the money,
     * so a JV pools it by equity, like tax.
     *
     * @param  array{cgst: int, sgst: int, igst: int}  $heads
     */
    public function invoice(Company $company, CarbonImmutable $date, Client $client, Category $category, int $taxable, array $heads, ?Partner $broughtBy = null, ?int $projectId = null, ?string $memo = null, ?Model $source = null, ?User $by = null, int $refundable = 0): JournalEntry
    {
        $this->assertKind($category, CategoryKind::Income);

        // IGST on an export with payment (D174) isn't billed: it is due back from the government.
        $lines = [LineData::debit($this->chart->receivable($client), $taxable + array_sum($heads) - $refundable, projectId: $projectId)];

        if ($refundable > 0) {
            $lines[] = LineData::debit($this->chart->gstRefund($company), $refundable);
        }

        $lines[] = LineData::credit($this->chart->income($category), $taxable, partnerId: $broughtBy?->id, sideId: $broughtBy?->side_id, projectId: $projectId);

        foreach ($heads as $head => $amount) {
            if ($amount > 0) {
                $lines[] = LineData::credit($this->chart->gstOutput($company, $head), $amount);
            }
        }

        return $this->post($company, $date, JournalType::Invoice, $lines, $memo, $source, $by);
    }

    /**
     * Money received against an invoice (D169): Dr M for what arrived, Dr TDS receivable for
     * what the client held back, Cr the client's receivable for what it settles. A foreign-
     * currency invoice (D173) is settled at its own rate (`$settled`); the difference is the
     * realised exchange gain or loss, attributed like the invoice's income. Into a foreign-
     * currency account the line carries the foreign amount too.
     */
    public function receipt(Company $company, CarbonImmutable $date, Client $client, int $amount, int $tds, MoneyAccount $into, ?string $memo = null, ?Model $source = null, ?User $by = null, ?int $settled = null, ?int $foreignMinor = null, ?Partner $broughtBy = null, ?int $projectId = null): JournalEntry
    {
        $money = LineData::debit($this->chart->money($into), $amount, sideId: $into->side_id);
        $lines = [$foreignMinor !== null && ! $into->currency->isHome() ? $money->inCurrency($into->currency->value, $foreignMinor) : $money];

        if ($tds > 0) {
            $lines[] = LineData::debit($this->chart->tdsReceivable($company), $tds);
        }

        $settled ??= $amount + $tds;
        $lines[] = LineData::credit($this->chart->receivable($client), $settled);

        if (($fx = $this->exchangeLine($company, $amount + $tds - $settled, $broughtBy, $projectId)) !== null) {
            $lines[] = $fx;
        }

        return $this->post($company, $date, JournalType::Receipt, $lines, $memo, $source, $by);
    }

    /**
     * A credit note (D169): the invoice's income and GST it covers come back off (Dr income,
     * attributed as the invoice was; Dr GST output), and the client owes that much less.
     *
     * @param  array{cgst: int, sgst: int, igst: int}  $heads
     */
    public function creditNote(Company $company, CarbonImmutable $date, Client $client, Category $category, int $taxable, array $heads, ?Partner $broughtBy = null, ?int $projectId = null, ?string $memo = null, ?Model $source = null, ?User $by = null, int $refundable = 0, ?int $settled = null): JournalEntry
    {
        $this->assertKind($category, CategoryKind::Income);

        $lines = [LineData::debit($this->chart->income($category), $taxable, partnerId: $broughtBy?->id, sideId: $broughtBy?->side_id, projectId: $projectId)];

        foreach ($heads as $head => $amount) {
            if ($amount > 0) {
                $lines[] = LineData::debit($this->chart->gstOutput($company, $head), $amount);
            }
        }

        // IGST claimed back on an export comes off what is due back, not off the client (D174).
        if ($refundable > 0) {
            $lines[] = LineData::credit($this->chart->gstRefund($company), $refundable);
        }

        $natural = $taxable + array_sum($heads) - $refundable;
        $settled ??= $natural;
        $lines[] = LineData::credit($this->chart->receivable($client), $settled, projectId: $projectId);

        // The last credit on a foreign-currency invoice clears what's left of it; a paisa of rounding is exchange.
        if (($fx = $this->exchangeLine($company, $natural - $settled, $broughtBy, $projectId)) !== null) {
            $lines[] = $fx;
        }

        return $this->post($company, $date, JournalType::CreditNote, $lines, $memo, $source, $by);
    }

    /** What's left of an invoice written off (D169): Dr Bad debts, attributed as its income was; Cr the client's receivable. */
    public function writeOff(Company $company, CarbonImmutable $date, Client $client, int $amount, ?Partner $broughtBy = null, ?int $projectId = null, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::WriteOff, [
            LineData::debit($this->chart->expense($this->chart->badDebtsCategory($company)), $amount, partnerId: $broughtBy?->id, sideId: $broughtBy?->side_id, projectId: $projectId),
            LineData::credit($this->chart->receivable($client), $amount, projectId: $projectId),
        ], $memo, $source, $by);
    }

    /**
     * Foreign currency sold for rupees (D172): Dr the rupee account for what the bank paid, Cr the
     * foreign-currency account at what the amount cost (with the foreign amount), and the
     * difference to exchange gain or loss. Both accounts are the same side's, so a JV's holdings
     * move only by the gain or loss.
     */
    public function fxConversion(Company $company, CarbonImmutable $date, MoneyAccount $from, MoneyAccount $to, int $minor, int $paise, int $carrying, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        $lines = [
            LineData::debit($this->chart->money($to), $paise, sideId: $to->side_id),
            LineData::credit($this->chart->money($from), $carrying, sideId: $from->side_id)->inCurrency($from->currency->value, -$minor),
        ];

        if (($fx = $this->exchangeLine($company, $paise - $carrying, null, null)) !== null) {
            $lines[] = $fx;
        }

        return $this->post($company, $date, JournalType::FxConversion, $lines, $memo, $source, $by);
    }

    /**
     * Money moved between two of the company's rupee accounts held by the same side, or both the
     * company's (D177): Dr the account it went to, Cr the one it left. A JV's holdings don't move.
     */
    public function transfer(Company $company, CarbonImmutable $date, MoneyAccount $from, MoneyAccount $to, int $amount, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        if ($from->side_id !== $to->side_id) {
            throw new LedgerException('Money between two sides is a settlement transfer, not a transfer between accounts.');
        }

        return $this->post($company, $date, JournalType::Transfer, [
            LineData::debit($this->chart->money($to), $amount, sideId: $to->side_id),
            LineData::credit($this->chart->money($from), $amount, sideId: $from->side_id),
        ], $memo, $source, $by);
    }

    /** An IGST refund on exports received (D174): Dr money, Cr IGST refund due. */
    public function gstRefund(Company $company, CarbonImmutable $date, int $amount, MoneyAccount $into, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        return $this->post($company, $date, JournalType::GstRefund, [
            LineData::debit($this->chart->money($into), $amount, sideId: $into->side_id),
            LineData::credit($this->chart->gstRefund($company), $amount),
        ], $memo, $source, $by);
    }

    /**
     * Foreign balances restated at a closing rate (D175): each receivable or foreign-currency
     * account up (Dr) or down (Cr) by its adjustment, the net to exchange gain or loss.
     *
     * @param  list<array{account: Account, moneyAccount: MoneyAccount|null, adjustment: int}>  $adjustments
     */
    public function fxRevaluation(Company $company, CarbonImmutable $date, array $adjustments, ?string $memo = null, ?Model $source = null, ?User $by = null): JournalEntry
    {
        $lines = [];
        $net = 0;

        foreach ($adjustments as $a) {
            $amount = $a['adjustment'];
            $line = $amount >= 0 ? LineData::debit($a['account'], $amount, sideId: $a['moneyAccount']?->side_id) : LineData::credit($a['account'], -$amount, sideId: $a['moneyAccount']?->side_id);
            $lines[] = $a['moneyAccount'] !== null ? $line->inCurrency($a['moneyAccount']->currency->value, 0) : $line;
            $net += $amount;
        }

        if (($fx = $this->exchangeLine($company, $net, null, null)) !== null) {
            $lines[] = $fx;
        }

        return $this->post($company, $date, JournalType::FxRevaluation, $lines, $memo, $source, $by);
    }

    /**
     * The line that balances an exchange difference: what the other lines leave over on the debit
     * side is a gain (Cr Exchange gain), on the credit side a loss (Dr Exchange loss).
     */
    private function exchangeLine(Company $company, int $debitsOverCredits, ?Partner $broughtBy, ?int $projectId): ?LineData
    {
        return match (true) {
            $debitsOverCredits > 0 => LineData::credit($this->chart->income($this->chart->fxGainCategory($company)), $debitsOverCredits, partnerId: $broughtBy?->id, sideId: $broughtBy?->side_id, projectId: $projectId),
            $debitsOverCredits < 0 => LineData::debit($this->chart->expense($this->chart->fxLossCategory($company)), -$debitsOverCredits, partnerId: $broughtBy?->id, sideId: $broughtBy?->side_id, projectId: $projectId),
            default => null,
        };
    }

    /**
     * The credit side of income: the income itself (with who brought it in), plus GST output
     * and TDS receivable when taxed (D161). Tax lines carry no side or partner.
     *
     * @return list<LineData>
     */
    private function incomeLines(Company $company, int $received, Category $category, ?Partner $broughtBy, ?int $projectId, ?IncomeTax $tax): array
    {
        if ($tax === null) {
            return [LineData::credit($this->chart->income($category), $received, partnerId: $broughtBy?->id, sideId: $broughtBy?->side_id, projectId: $projectId)];
        }

        if ($tax->received() !== $received) {
            throw new LedgerException('The amount received must be the invoice less TDS ('.Money::format($tax->received()).').');
        }

        $lines = [LineData::credit($this->chart->income($category), $tax->taxable, partnerId: $broughtBy?->id, sideId: $broughtBy?->side_id, projectId: $projectId)];

        foreach ($tax->heads() as $head => $amount) {
            $lines[] = LineData::credit($this->chart->gstOutput($company, $head), $amount);
        }

        if ($tax->tds > 0) {
            $lines[] = LineData::debit($this->chart->tdsReceivable($company), $tax->tds);
        }

        return $lines;
    }

    /** @return array{0: int|null, 1: int|null, 2: int|null} partner, side, member the cost is attributed to */
    private function attribution(PayerLine $payer): array
    {
        if ($payer->partner !== null) {
            return [$payer->partner->id, $payer->partner->side_id, null];
        }

        if ($payer->member !== null) {
            return [$payer->member->partner_id, $this->memberSide($payer->member), $payer->member->id];
        }

        // The company paid: from a side account it's that side's cost; from the company account, nobody's.
        return [null, $payer->from?->side_id, null];
    }

    private function paymentLine(PayerLine $payer): LineData
    {
        if (! $payer->isPersonal()) {
            /** @var MoneyAccount $from */
            $from = $payer->from;

            return LineData::credit($this->chart->money($from), $payer->amount, sideId: $from->side_id);
        }

        if ($payer->partner !== null) {
            return LineData::credit($this->chart->partnerCurrent($payer->partner), $payer->amount, partnerId: $payer->partner->id, sideId: $payer->partner->side_id);
        }

        if ($payer->member !== null) {
            return LineData::credit($this->chart->reimbursementsPayable($payer->member), $payer->amount, partnerId: $payer->member->partner_id, sideId: $this->memberSide($payer->member), memberId: $payer->member->id);
        }

        throw new LedgerException('The company can only pay from one of its accounts.');
    }

    /** The side of the partner a member bills to (JV), or null. */
    private function memberSide(Member $member): ?int
    {
        $sideId = Partner::query()->withoutGlobalScope('company')->whereKey($member->partner_id)->value('side_id');

        return is_numeric($sideId) ? (int) $sideId : null;
    }

    private function assertKind(Category $category, CategoryKind $kind): void
    {
        if ($category->kind !== $kind) {
            throw new LedgerException("“{$category->name}” isn’t an {$kind->value} category.");
        }
    }

    /** @param list<LineData> $lines */
    private function post(Company $company, CarbonImmutable $date, JournalType $type, array $lines, ?string $memo, ?Model $source, ?User $by): JournalEntry
    {
        // A foreign-currency account (D172) only moves with its foreign amount, so what it holds stays right.
        foreach ($lines as $line) {
            if ($line->account->role === AccountRole::Money && $line->currency === null && $line->account->money_account_id !== null) {
                $currency = DB::table('money_accounts')->where('id', $line->account->money_account_id)->value('currency');

                if (is_string($currency) && $currency !== Currency::INR->value) {
                    throw new LedgerException('“'.$line->account->name.'” holds '.$currency.'. It takes receipts in '.$currency.' and conversions to rupees; pay from a rupee account.');
                }
            }
        }

        return $this->poster->post($company, new EntryData($date, $type, $lines, $memo, $source, $by));
    }
}
