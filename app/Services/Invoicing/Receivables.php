<?php

declare(strict_types=1);

namespace App\Services\Invoicing;

use App\Enums\AccountRole;
use App\Ledger\Lines;
use App\Ledger\Period;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\InvoiceWriteOff;
use App\Services\Fx\Revaluations;
use Carbon\CarbonImmutable;

/**
 * Who owes what, as on a date (D169): every invoice issued by then, less what was received,
 * credited and written off by then, aged by days past its due date: not yet due, 1–30,
 * 31–60, 61–90 and over 90. The total ties to the trade receivable accounts on that date
 * (the tie test checks it); `ledger` carries that balance so the page can show they agree.
 * Balances are what each invoice was booked at less what came off it (D173), plus a year-end
 * revaluation while it is in force (D175); a foreign-currency invoice shows its own balance too.
 */
final class Receivables
{
    public const array BUCKETS = ['current' => 'Not yet due', 'd30' => '1–30 days', 'd60' => '31–60 days', 'd90' => '61–90 days', 'older' => 'Over 90 days'];

    /**
     * @return array{asOf: string, buckets: array<string, int>, total: int, ledger: int, clients: list<array{id: int, name: string, buckets: array<string, int>, total: int, oldest: int}>, invoices: list<array{id: int, number: string, client: string, clientId: int, issueDate: string, dueDate: string, total: int, balance: int, currency: string, foreignBalance: int|null, daysOverdue: int, bucket: string}>}
     */
    public function aging(Company $company, CarbonImmutable $asOf): array
    {
        $on = $asOf->toDateString();
        $settled = fn (string $model, string $date, string $column) => $model::query()->withoutGlobalScope('company')
            ->where('company_id', $company->id)->whereDate($date, '<=', $on)
            ->groupBy('invoice_id')->selectRaw("invoice_id, COALESCE(SUM({$column}), 0) as amount")->pluck('amount', 'invoice_id');

        $received = $settled(InvoicePayment::class, 'received_on', 'settled_paise');
        $credited = $settled(CreditNote::class, 'issued_on', 'settled_paise');
        $written = $settled(InvoiceWriteOff::class, 'written_off_on', 'settled_paise');
        $foreign = [
            $settled(InvoicePayment::class, 'received_on', 'foreign_minor'),
            $settled(CreditNote::class, 'issued_on', 'foreign_total_minor'),
            $settled(InvoiceWriteOff::class, 'written_off_on', 'foreign_minor'),
        ];
        $revalued = app(Revaluations::class)->adjustmentsOn($company, $asOf);

        $invoices = Invoice::query()->withoutGlobalScope('company')->where('company_id', $company->id)
            ->where('status', 'issued')->whereDate('issue_date', '<=', $on)
            ->with('client:id,name,legal_name')->orderBy('due_date')->orderBy('id')->get();

        $blank = array_fill_keys(array_keys(self::BUCKETS), 0);
        $buckets = $blank;
        $clients = [];
        $rows = [];

        foreach ($invoices as $invoice) {
            $balance = $invoice->payable_paise - (int) ($received[$invoice->id] ?? 0) - (int) ($credited[$invoice->id] ?? 0) - (int) ($written[$invoice->id] ?? 0)
                + ($revalued[$invoice->id] ?? 0);
            $foreignBalance = $invoice->isForeign()
                ? (int) $invoice->foreign_total_minor - array_sum(array_map(fn ($part) => (int) ($part[$invoice->id] ?? 0), $foreign))
                : null;

            if ($balance === 0) {
                continue;
            }

            $days = $invoice->due_date->lt($asOf) ? (int) $invoice->due_date->diffInDays($asOf) : 0;
            $bucket = self::bucket($days);
            $buckets[$bucket] += $balance;

            $clients[$invoice->client_id] ??= ['id' => $invoice->client_id, 'name' => $invoice->client->name, 'buckets' => $blank, 'total' => 0, 'oldest' => 0];
            $clients[$invoice->client_id]['buckets'][$bucket] += $balance;
            $clients[$invoice->client_id]['total'] += $balance;
            $clients[$invoice->client_id]['oldest'] = max($clients[$invoice->client_id]['oldest'], $days);

            $rows[] = [
                'id' => $invoice->id,
                'number' => (string) $invoice->number,
                'client' => $invoice->client->name,
                'clientId' => $invoice->client_id,
                'issueDate' => $invoice->issue_date->toDateString(),
                'dueDate' => $invoice->due_date->toDateString(),
                'total' => $invoice->total_paise,
                'balance' => $balance,
                'currency' => $invoice->currency->value,
                'foreignBalance' => $foreignBalance,
                'daysOverdue' => $days,
                'bucket' => $bucket,
            ];
        }

        usort($clients, fn (array $a, array $b) => $b['total'] <=> $a['total'] ?: strcmp($a['name'], $b['name']));
        usort($rows, fn (array $a, array $b) => $b['daysOverdue'] <=> $a['daysOverdue'] ?: $a['id'] <=> $b['id']);

        return [
            'asOf' => $on,
            'buckets' => $buckets,
            'total' => array_sum($buckets),
            'ledger' => self::ledger($company, $asOf),
            'clients' => $clients,
            'invoices' => $rows,
        ];
    }

    /** The trade receivable accounts' balance on a date. */
    public static function ledger(Company $company, CarbonImmutable $asOf): int
    {
        return (int) Lines::in($company, Period::asOf($asOf))->where('a.role', AccountRole::Receivable->value)
            ->selectRaw('COALESCE(SUM(l.debit_paise - l.credit_paise), 0) as balance')->value('balance');
    }

    public static function bucket(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 0 => 'current',
            $daysOverdue <= 30 => 'd30',
            $daysOverdue <= 60 => 'd60',
            $daysOverdue <= 90 => 'd90',
            default => 'older',
        };
    }
}
