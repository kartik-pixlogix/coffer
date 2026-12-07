<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ComplianceItem;
use App\Models\Partner;
use App\Models\User;
use App\Services\Compliance\ComplianceCalendar;
use App\Services\Partners\PartnerStatements;
use App\Support\CurrentCompany;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The compliance calendar (D185, D186) and partner statements (D187). No design board covers
 * them (v2): they use the Statements look.
 */
final class ComplianceController extends Controller
{
    public function index(Request $request, CurrentCompany $current, ComplianceCalendar $calendar): Response
    {
        $company = $current->require();
        /** @var User $user */
        $user = $request->user();
        $today = CarbonImmutable::today();
        $calendar->sync($company, $today->subMonths(3), $today->addMonths(6));

        $row = fn (ComplianceItem $i) => [
            'id' => $i->id,
            'title' => $i->title,
            'authority' => $i->authority,
            'period' => $i->period,
            'dueOn' => $i->due_on->toDateString(),
            'daysLeft' => (int) $today->diffInDays($i->due_on, false),
            'doneAt' => $i->done_at?->toIso8601String(),
            'doneBy' => $i->doneBy?->name,
            'note' => $i->note,
        ];

        $items = ComplianceItem::query()->with('doneBy:id,name')
            ->whereBetween('due_on', [$today->subMonths(3)->toDateString(), $today->addMonths(6)->toDateString()])
            ->orderBy('due_on')->orderBy('id')->get();

        return Inertia::render('compliance/index', [
            'overdue' => $items->filter(fn (ComplianceItem $i) => $i->isOverdue($today))->map($row)->values(),
            'upcoming' => $items->filter(fn (ComplianceItem $i) => $i->done_at === null && ! $i->isOverdue($today))->map($row)->values(),
            'done' => $items->filter(fn (ComplianceItem $i) => $i->done_at !== null)->sortByDesc('done_at')->take(30)->map($row)->values(),
            'entityType' => $company->entity_type->label(),
            'partners' => $user->can('page.capital_accounts')
                ? Partner::query()->whereNull('archived_at')->orderBy('position')->orderBy('id')->get()->map(fn (Partner $p) => ['value' => (string) $p->id, 'label' => $p->name])->values()
                : [],
            'lastMonth' => $today->subMonthNoOverflow()->format('Y-m'),
            'abilities' => ['manage' => $user->can('action.compliance.manage')],
        ]);
    }

    public function done(Request $request, ComplianceItem $item): RedirectResponse
    {
        abort_unless($request->user()?->can('action.compliance.manage'), 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:200']]);

        if ($item->done_at !== null) {
            throw ValidationException::withMessages(['item' => 'This is already marked done.']);
        }

        $item->update(['done_at' => now(), 'done_by' => $request->user()->id, 'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null]);
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$item->title} ({$item->period}) marked done"]);

        return back();
    }

    public function undo(Request $request, ComplianceItem $item): RedirectResponse
    {
        abort_unless($request->user()?->can('action.compliance.manage'), 403);
        $item->update(['done_at' => null, 'done_by' => null]);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Marked as not done']);

        return back();
    }

    public function statement(Request $request, Partner $partner, CurrentCompany $current, PartnerStatements $statements): HttpResponse
    {
        abort_unless($request->user()?->can('page.capital_accounts'), 403);
        $month = $request->validate(['month' => ['required', 'date_format:Y-m']])['month'];
        $first = CarbonImmutable::parse($month.'-01');
        abort_if($first->gt(CarbonImmutable::today()), 422, 'That month hasn’t started.');

        return response($statements->render($current->require(), $partner, $first), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.PartnerStatements::filename($partner, $first).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
