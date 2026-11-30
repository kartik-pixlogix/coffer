<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CompanyRole;
use App\Ledger\FiscalYears;
use App\Models\FiscalYear;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accountant\BooksExport;
use App\Services\Accountant\Referrals;
use App\Services\Accountant\TallyExport;
use App\Services\Accountant\YearEndPack;
use App\Services\Audit\AuditTrail;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Exports for the accountant (D182, D183): Tally XML, Zoho Books journals and the journal for
 * any dates, and the year-end pack as one ZIP; each export is in the audit trail. An
 * accountant also finds their referral link here (D184).
 */
final class ExportsController extends Controller
{
    private const int MAX_DAYS = 400;

    public function index(Request $request, CurrentCompany $current, FiscalYears $years, Referrals $referrals): Response
    {
        $company = $current->require();
        /** @var User $user */
        $user = $request->user();
        $today = CarbonImmutable::today();
        $year = $years->forDate($company, $today);

        return Inertia::render('exports/index', [
            'years' => FiscalYear::query()->orderByDesc('starts_on')->get()->map(fn (FiscalYear $y) => [
                'value' => (string) $y->id, 'label' => $y->label.($y->closed_at !== null ? ' (closed)' : ''),
            ])->values(),
            'currentYearId' => $year->id,
            'defaults' => ['from' => $today->subMonthNoOverflow()->startOfMonth()->toDateString(), 'to' => $today->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'today' => $today->toDateString(),
            'referral' => $this->isAccountant($user) ? [
                'url' => $referrals->link($user),
                'clients' => Workspace::query()->where('referred_by', $user->id)->count(),
                'discountPct' => (int) config('billing.referral_discount_pct', 10),
            ] : null,
        ]);
    }

    public function download(Request $request, string $format, CurrentCompany $current, TallyExport $tally, BooksExport $books, AuditTrail $audit): HttpResponse
    {
        abort_unless(in_array($format, ['tally', 'zoho', 'journal', 'ledgers'], true), 404);
        $company = $current->require();
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        abort_if($from->diffInDays($to) > self::MAX_DAYS, 422, 'Export up to 400 days at a time.');

        $audit->record($company->id, 'exported', label: match ($format) {
            'tally' => 'Tally XML',
            'zoho' => 'Zoho Books journals',
            'journal' => 'Journal (CSV)',
            default => 'Ledgers (Excel)',
        }, changes: ['from' => $from->toDateString(), 'to' => $to->toDateString()]);

        $name = str($company->name)->slug().'-'.$format.'-'.$from->toDateString().'-to-'.$to->toDateString();
        $headers = ['Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff'];

        if ($format === 'ledgers') {
            return response()->download($books->ledgersXlsx($company, $from, $to), $name.'.xlsx', $headers)->deleteFileAfterSend();
        }

        [$body, $type, $extension] = match ($format) {
            'tally' => [$tally->xml($company, $from, $to), 'application/xml', 'xml'],
            'zoho' => [$books->zohoCsv($company, $from, $to), 'text/csv', 'csv'],
            default => [$books->journalCsv($company, $from, $to), 'text/csv', 'csv'],
        };

        return response($body, 200, [...$headers, 'Content-Type' => $type.'; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'.'.$extension.'"']);
    }

    public function pack(Request $request, FiscalYear $fiscalYear, CurrentCompany $current, YearEndPack $pack, AuditTrail $audit): BinaryFileResponse
    {
        $company = $current->require();
        $audit->record($company->id, 'exported', label: 'Year-end pack '.$fiscalYear->label, changes: ['year' => $fiscalYear->label]);
        $name = str($company->name)->slug().'-year-end-'.str($fiscalYear->label)->slug().'.zip';

        return response()->download($pack->build($company, $fiscalYear), $name, ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store, private'])->deleteFileAfterSend();
    }

    private function isAccountant(User $user): bool
    {
        return Membership::query()->where('user_id', $user->id)->where('role', CompanyRole::Accountant->value)->exists();
    }
}
