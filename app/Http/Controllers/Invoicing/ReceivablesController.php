<?php

declare(strict_types=1);

namespace App\Http\Controllers\Invoicing;

use App\Http\Controllers\Controller;
use App\Services\Audit\AuditTrail;
use App\Services\Invoicing\Receivables;
use App\Services\Reports\Exports\Xlsx;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Receivables (D169): who owes what as on a date, aged, tied to the trade receivable accounts. */
final class ReceivablesController extends Controller
{
    public function index(Request $request, CurrentCompany $current, Receivables $receivables): Response
    {
        $asOf = $this->asOf($request);

        return Inertia::render('receivables/index', [
            'aging' => $receivables->aging($current->require(), $asOf),
            'buckets' => Receivables::BUCKETS,
            'today' => CarbonImmutable::today()->toDateString(),
        ]);
    }

    public function export(Request $request, CurrentCompany $current, Receivables $receivables, Xlsx $xlsx, AuditTrail $audit): BinaryFileResponse
    {
        $company = $current->require();
        $asOf = $this->asOf($request);
        $aging = $receivables->aging($company, $asOf);
        $labels = array_values(Receivables::BUCKETS);

        $file = $xlsx->write([
            ['name' => 'By client', 'header' => ['Client', ...$labels, 'Total'], 'rows' => array_map(fn (array $c): array => [
                $c['name'], ...array_map(fn (int $v): array => Xlsx::money($v), array_values($c['buckets'])), Xlsx::money($c['total']),
            ], $aging['clients'])],
            ['name' => 'Invoices', 'header' => ['Invoice', 'Client', 'Date', 'Due', 'Days overdue', 'Total', 'Owed'], 'rows' => array_map(fn (array $i): array => [
                $i['number'], $i['client'], $i['issueDate'], $i['dueDate'], $i['daysOverdue'], Xlsx::money($i['total']), Xlsx::money($i['balance']),
            ], $aging['invoices'])],
        ]);

        $audit->record($company->id, 'exported', label: 'Receivables as on '.$asOf->format('j M Y'));

        return response()->download($file, 'receivables-'.$asOf->toDateString().'.xlsx')->deleteFileAfterSend();
    }

    private function asOf(Request $request): CarbonImmutable
    {
        $value = $request->query('as_of');

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            ? CarbonImmutable::parse($value)->min(CarbonImmutable::today())
            : CarbonImmutable::today();
    }
}
