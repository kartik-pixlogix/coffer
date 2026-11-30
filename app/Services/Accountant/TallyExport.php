<?php

declare(strict_types=1);

namespace App\Services\Accountant;

use App\Enums\AccountRole;
use App\Enums\JournalType;
use App\Enums\MoneyAccountKind;
use App\Models\Account;
use App\Models\Client;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\MoneyAccount;
use App\Services\Tax\GstStates;
use Carbon\CarbonImmutable;
use XMLWriter;

/**
 * Books for Tally (D182): one XML file in Tally's import format (ENVELOPE › IMPORTDATA) with
 * the ledgers as masters, each under the Tally group it belongs in, then every voucher in the
 * period with its ledger entries. Tally signs amounts the other way round (a debit is negative
 * with ISDEEMEDPOSITIVE Yes). A voucher touching only bank or cash is a Contra, money in a
 * Receipt, money out a Payment, invoices Sales and credit notes Credit Note, the rest Journal.
 * Reversed entries and their reversals both go, as the books keep both. Works for TallyPrime
 * and Tally.ERP 9 [VERIFY] with the pilot CA.
 */
final class TallyExport
{
    /** The Tally group each kind of account sits under. */
    private const array GROUPS = [
        'money_bank' => 'Bank Accounts',
        'money_cash' => 'Cash-in-Hand',
        'partner_current' => 'Capital Account',
        'capital' => 'Capital Account',
        'loans_payable' => 'Loans (Liability)',
        'reimbursements_payable' => 'Current Liabilities',
        'income' => 'Sales Accounts',
        'expense' => 'Indirect Expenses',
        'gst_input' => 'Duties & Taxes',
        'gst_output' => 'Duties & Taxes',
        'rcm_payable' => 'Duties & Taxes',
        'tds_payable' => 'Duties & Taxes',
        'tds_receivable' => 'Loans & Advances (Asset)',
        'gst_refund' => 'Loans & Advances (Asset)',
        'receivable' => 'Sundry Debtors',
    ];

    public function xml(Company $company, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $entries = JournalEntry::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->with(['lines' => fn ($q) => $q->withoutGlobalScope('company')->with(['account' => fn ($a) => $a->withoutGlobalScope('company')])])
            ->orderBy('date')->orderBy('id')->get();

        $accounts = Account::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->whereIn('id', JournalLine::query()->withoutGlobalScope('company')->where('company_id', $company->id)->whereBetween('date', [$from->toDateString(), $to->toDateString()])->select('account_id'))
            ->orderBy('code')->get();

        $x = new XMLWriter;
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('ENVELOPE');
        $x->startElement('HEADER');
        $x->writeElement('TALLYREQUEST', 'Import Data');
        $x->endElement();
        $x->startElement('BODY');

        $this->section($x, $company, 'All Masters', function (XMLWriter $x) use ($accounts): void {
            foreach ($accounts as $account) {
                $this->ledger($x, $account);
            }
        });

        $this->section($x, $company, 'Vouchers', function (XMLWriter $x) use ($entries): void {
            foreach ($entries as $entry) {
                $this->voucher($x, $entry);
            }
        });

        $x->endElement();
        $x->endElement();
        $x->endDocument();

        return $x->outputMemory();
    }

    /** @param \Closure(XMLWriter): void $body */
    private function section(XMLWriter $x, Company $company, string $report, \Closure $body): void
    {
        $x->startElement('IMPORTDATA');
        $x->startElement('REQUESTDESC');
        $x->writeElement('REPORTNAME', $report);
        $x->startElement('STATICVARIABLES');
        $x->writeElement('SVCURRENTCOMPANY', $company->legal_name ?? $company->name);
        $x->endElement();
        $x->endElement();
        $x->startElement('REQUESTDATA');
        $body($x);
        $x->endElement();
        $x->endElement();
    }

    private function ledger(XMLWriter $x, Account $account): void
    {
        $name = self::ledgerName($account);
        $x->startElement('TALLYMESSAGE');
        $x->writeAttribute('xmlns:UDF', 'TallyUDF');
        $x->startElement('LEDGER');
        $x->writeAttribute('NAME', $name);
        $x->writeAttribute('ACTION', 'Create');
        $x->startElement('NAME.LIST');
        $x->writeAttribute('TYPE', 'String');
        $x->writeElement('NAME', $name);
        $x->endElement();
        $x->writeElement('PARENT', $this->group($account));
        $x->writeElement('ISBILLWISEON', $account->role === AccountRole::Receivable ? 'Yes' : 'No');

        $head = match ($account->tax_key ?? null) {
            'cgst' => 'Central Tax',
            'sgst' => 'State Tax',
            'igst', 'igst_refund' => 'Integrated Tax',
            default => null,
        };

        if (in_array($account->role, [AccountRole::GstInput, AccountRole::GstOutput, AccountRole::RcmPayable], true) && $head !== null) {
            $x->writeElement('TAXTYPE', 'GST');
            $x->writeElement('GSTDUTYHEAD', $head);
        } elseif ($account->role === AccountRole::TdsPayable) {
            $x->writeElement('TAXTYPE', 'TDS');
        }

        if ($account->role === AccountRole::Receivable && $account->client_id !== null) {
            $client = Client::query()->withoutGlobalScope('company')->withTrashed()->find($account->client_id);

            if ($client?->gstin !== null) {
                $x->writeElement('PARTYGSTIN', $client->gstin);
                $x->writeElement('GSTREGISTRATIONTYPE', 'Regular');
            }

            if ($client?->state_code !== null) {
                $x->writeElement('LEDSTATENAME', (string) GstStates::name($client->state_code));
            }
        }

        $x->endElement();
        $x->endElement();
    }

    private function voucher(XMLWriter $x, JournalEntry $entry): void
    {
        $type = $this->voucherType($entry);
        $x->startElement('TALLYMESSAGE');
        $x->writeAttribute('xmlns:UDF', 'TallyUDF');
        $x->startElement('VOUCHER');
        $x->writeAttribute('VCHTYPE', $type);
        $x->writeAttribute('ACTION', 'Create');
        $x->writeElement('DATE', $entry->date->format('Ymd'));
        $x->writeElement('EFFECTIVEDATE', $entry->date->format('Ymd'));
        $x->writeElement('VOUCHERTYPENAME', $type);
        $x->writeElement('VOUCHERNUMBER', $entry->voucher_no ?? (string) $entry->id);
        $x->writeElement('NARRATION', (string) ($entry->memo ?? $entry->type->label()));

        foreach ($entry->lines as $line) {
            $debit = $line->debit_paise > 0;
            $x->startElement('ALLLEDGERENTRIES.LIST');
            $x->writeElement('LEDGERNAME', self::ledgerName($line->account));
            $x->writeElement('ISDEEMEDPOSITIVE', $debit ? 'Yes' : 'No');
            $x->writeElement('AMOUNT', self::amount($debit ? -$line->debit_paise : $line->credit_paise));
            $x->endElement();
        }

        $x->endElement();
        $x->endElement();
    }

    private function voucherType(JournalEntry $entry): string
    {
        if ($entry->type === JournalType::Invoice) {
            return 'Sales';
        }

        if ($entry->type === JournalType::CreditNote) {
            return 'Credit Note';
        }

        $money = $entry->lines->filter(fn (JournalLine $l) => $l->account->role === AccountRole::Money);
        $other = $entry->lines->count() - $money->count();
        $in = $money->sum('debit_paise');
        $out = $money->sum('credit_paise');

        return match (true) {
            $money->isEmpty() => 'Journal',
            $other === 0 => 'Contra',
            $in > 0 && $out === 0 => 'Receipt',
            $out > 0 && $in === 0 => 'Payment',
            default => 'Journal',
        };
    }

    private function group(Account $account): string
    {
        if ($account->role === AccountRole::Money) {
            $kind = MoneyAccount::query()->withoutGlobalScope('company')->whereKey($account->money_account_id)->value('kind');

            return self::GROUPS[$kind === MoneyAccountKind::Cash || $kind === MoneyAccountKind::Cash->value ? 'money_cash' : 'money_bank'];
        }

        return self::GROUPS[$account->role->value];
    }

    /** A ledger name Tally accepts: the account's name without characters Tally reserves. */
    public static function ledgerName(Account $account): string
    {
        return trim((string) preg_replace('/[<>&"]/', ' ', str_replace(' — ', ' - ', $account->name)));
    }

    /** "-8450.00": rupees with two decimals, Tally's sign. */
    private static function amount(int $paise): string
    {
        return ($paise < 0 ? '-' : '').intdiv(abs($paise), 100).'.'.str_pad((string) (abs($paise) % 100), 2, '0', STR_PAD_LEFT);
    }
}
