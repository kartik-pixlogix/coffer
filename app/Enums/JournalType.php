<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a journal entry records (spec §4.2). A reversal keeps the type of the entry it
 * reverses (and points at it with `reverses_id`), so it nets out of the same figures.
 */
enum JournalType: string
{
    case Opening = 'opening';
    case Income = 'income';
    case Expense = 'expense';
    case Reimbursement = 'reimbursement';
    case Salary = 'salary';
    case Contribution = 'contribution';
    case Drawing = 'drawing';
    case Loan = 'loan';
    case Repayment = 'repayment';
    case LoanConversion = 'loan_conversion';
    case Settlement = 'settlement';
    case FyClose = 'fy_close';
    case GstPayment = 'gst_payment';
    case TdsChallan = 'tds_challan';
    /** Invoicing (D166): a sales invoice, a receipt against one, a credit note and a bad debt written off. */
    case Invoice = 'invoice';
    case Receipt = 'receipt';
    case CreditNote = 'credit_note';
    case WriteOff = 'write_off';
    /** Multi-currency (D172, D175) and export refunds (D174). */
    case FxConversion = 'fx_conversion';
    case FxRevaluation = 'fx_revaluation';
    case GstRefund = 'gst_refund';
    /** Money moved between two of the company's own accounts held by the same side (D177). */
    case Transfer = 'transfer';

    public function label(): string
    {
        return match ($this) {
            self::Opening => 'Opening balance',
            self::Income => 'Income',
            self::Expense => 'Expense',
            self::Reimbursement => 'Reimbursement',
            self::Salary => 'Salary',
            self::Contribution => 'Capital contribution',
            self::Drawing => 'Drawing',
            self::Loan => 'Loan',
            self::Repayment => 'Loan repayment',
            self::LoanConversion => 'Loan conversion',
            self::Settlement => 'Settlement transfer',
            self::FyClose => 'Year-end close',
            self::GstPayment => 'GST payment',
            self::TdsChallan => 'TDS deposit',
            self::Invoice => 'Sales invoice',
            self::Receipt => 'Receipt',
            self::CreditNote => 'Credit note',
            self::WriteOff => 'Bad debt written off',
            self::FxConversion => 'Currency conversion',
            self::FxRevaluation => 'Exchange revaluation',
            self::GstRefund => 'IGST refund',
            self::Transfer => 'Transfer between accounts',
        };
    }

    /** The voucher series code (D154): INC/2026-27/0001. */
    public function voucherCode(): string
    {
        return match ($this) {
            self::Opening => 'OPN',
            self::Income => 'INC',
            self::Expense => 'EXP',
            self::Reimbursement => 'RMB',
            self::Salary => 'SAL',
            self::Contribution => 'CAP',
            self::Drawing => 'DRW',
            self::Loan => 'LON',
            self::Repayment => 'RPY',
            self::LoanConversion => 'LCV',
            self::Settlement => 'STL',
            self::FyClose => 'FYC',
            self::GstPayment => 'GST',
            self::TdsChallan => 'TDS',
            // The invoice and credit note series are their GST serial numbers (Rule 46: ≤ 16 characters).
            self::Invoice => 'INV',
            self::Receipt => 'RCT',
            self::CreditNote => 'CRN',
            self::WriteOff => 'WOF',
            self::FxConversion => 'FXC',
            self::FxRevaluation => 'FXR',
            self::GstRefund => 'GRF',
            self::Transfer => 'TRF',
        };
    }
}
