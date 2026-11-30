<?php

declare(strict_types=1);

use App\Enums\CompanyRole;
use App\Enums\EntityType;
use App\Enums\GstRegistration;
use App\Ledger\OpeningBalance;
use App\Ledger\Period;
use App\Ledger\Postings;
use App\Ledger\SettlementCalculator;
use App\Mail\PartnerStatementMail;
use App\Models\ComplianceItem;
use App\Notifications\Events\ComplianceDue;
use App\Services\Compliance\ComplianceCalendar;
use App\Services\Partners\PartnerStatements;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Compliance calendar and partner statements (D185–D188): the dates each kind of company owes,
| reminders on schedule and once each, marking done, and statements that match the Capital
| accounts and Settlements pages.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow('2026-11-15 10:00:00');
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

test('a regular GST company with a TAN, a private limited, owes these dates', function () {
    $books = invoicingBooks();
    $books->company->update(['tan' => 'PNEV01234B', 'entity_type' => EntityType::PrivateLimited]);
    $due = collect(app(ComplianceCalendar::class)->due($books->company->fresh(), CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse('2026-12-31')))
        ->map(fn (array $d) => $d['key'].' '.$d['period'].' '.$d['due_on'])->all();

    expect($due)->toContain(
        'tds_payment Oct 2026 2026-11-07',
        'gstr1 Oct 2026 2026-11-11',
        'gstr3b Oct 2026 2026-11-20',
        'mgt7 FY 2025-26 2026-11-29',
        'tds_payment Nov 2026 2026-12-07',
        'gstr1 Nov 2026 2026-12-11',
        'advance_tax_12 FY 2026-27 2026-12-15',
        'gstr3b Nov 2026 2026-12-20',
        'gstr9 FY 2025-26 2026-12-31',
    );
});

test('March’s TDS is due on 30 April; a composition company files CMP-08; no TAN means no TDS dates', function () {
    $books = invoicingBooks();
    $books->company->update(['tan' => 'PNEV01234B', 'gst_registration' => GstRegistration::Composition]);
    $due = collect(app(ComplianceCalendar::class)->due($books->company->fresh(), CarbonImmutable::parse('2027-04-01'), CarbonImmutable::parse('2027-04-30')))->pluck('due_on', 'key');

    expect($due['tds_payment'])->toBe('2027-04-30')
        ->and($due['cmp08_q4'])->toBe('2027-04-18')
        ->and($due['gstr4'])->toBe('2027-04-30')
        ->and($due->has('gstr3b'))->toBeFalse();

    $books->company->update(['tan' => null]);
    expect(collect(app(ComplianceCalendar::class)->due($books->company->fresh(), CarbonImmutable::parse('2027-04-01'), CarbonImmutable::parse('2027-04-30')))->pluck('key'))->not->toContain('tds_payment');
});

test('reminders go 7 days before, the day before, on the day and the day after, each once, until done', function () {
    Notification::fake();
    $books = invoicingBooks();
    $partner = userWithRole(CompanyRole::Partner, $books->company);
    $member = userWithRole(CompanyRole::Member, $books->company);
    $run = fn (string $day) => [CarbonImmutable::setTestNow($day.' 08:00:00'), $this->artisan('coffer:compliance')->assertSuccessful()];

    $run('2026-11-13'); // GSTR-3B for October is due on the 20th: 7 days.
    $run('2026-11-13'); // Again the same day: nothing new.
    $gstr3b = fn () => Notification::sent($partner, ComplianceDue::class)->filter(fn (ComplianceDue $n) => str_contains($n->toArray($partner)['title'], 'GSTR-3B'));

    expect($gstr3b())->toHaveCount(1)
        ->and(Notification::sent($member, ComplianceDue::class))->toHaveCount(0);

    $run('2026-11-19');
    $run('2026-11-20');
    expect($gstr3b())->toHaveCount(3);

    ComplianceItem::query()->where('key', 'gstr3b')->where('period', 'Oct 2026')->sole()->update(['done_at' => now()]);
    $run('2026-11-21');
    expect($gstr3b())->toHaveCount(3);
});

test('the Compliance page lists what is due; Partners mark items done with a note, Viewers only look', function () {
    $books = invoicingBooks();
    $this->actingAs($books->admin);

    $this->get(route('compliance.index'))->assertInertia(fn (Assert $p) => $p->component('compliance/index')->where('upcoming.0.title', 'GSTR-3B and GST payment'));
    $item = ComplianceItem::query()->where('key', 'gstr3b')->where('period', 'Oct 2026')->sole();

    $partner = userWithRole(CompanyRole::Partner, $books->company);
    $this->actingAs($partner)->post(route('compliance.done', $item), ['note' => 'ARN AA271126001'])->assertRedirect();
    expect($item->fresh()->done_at)->not->toBeNull()->and($item->fresh()->note)->toBe('ARN AA271126001');

    $viewer = userWithRole(CompanyRole::Viewer, $books->company);
    $this->actingAs($viewer)->get(route('compliance.index'))->assertOk();
    $this->actingAs($viewer)->post(route('compliance.undo', $item))->assertForbidden();

    $this->actingAs(userWithRole(CompanyRole::Member, $books->company))->get(route('compliance.index'))->assertForbidden();
});

test('a partner statement matches the Capital accounts and Settlements pages', function () {
    $books = jvBooks(openingPaise: 2_00_000_00);
    app(OpeningBalance::class)->post($books->company, fyDay());
    $p = app(Postings::class);
    $p->contribution($books->company, fyDay(10), $books->aarav, 1_00_000_00, $books->vertexAccount);
    $p->incomeToAccount($books->company, fyDay(40), 3_00_000_00, category($books->company, 'income', 'Project'), $books->vertexAccount, $books->aarav);
    $p->drawing($books->company, fyDay(60), $books->aarav, 25_000_00, $books->vertexAccount);
    $p->loan($books->company, fyDay(70), $books->aarav, 50_000_00, $books->vertexAccount);
    $admin = userWithRole(CompanyRole::Admin, $books->company);
    $this->actingAs($admin);

    $statement = app(PartnerStatements::class)->data($books->company, $books->aarav, CarbonImmutable::parse('2026-10-01'));
    $capital = null;
    $this->get(route('capital-accounts.index'))->assertInertia(function (Assert $page) use (&$capital) {
        $capital = $page->toArray()['props'];
    });
    $row = collect($capital['statement'])->firstWhere('partnerId', $books->aarav->id);
    $settlement = app(SettlementCalculator::class)->calculate($books->company, Period::between(fyDay(), CarbonImmutable::parse('2026-10-31')));

    expect($statement['closing'])->toBe($row['closingPaise'])
        ->and($statement['contributions'])->toBe(1_00_000_00)
        ->and($statement['drawings'])->toBe(25_000_00)
        ->and($statement['profit'])->toBe($row['profitPaise'])
        ->and($statement['loans'])->toBe(50_000_00)
        ->and($statement['settlement'])->toBe($settlement->sides[$books->vertex->id]->remaining);

    $this->get(route('partners.statement', ['partner' => $books->aarav->id, 'month' => '2026-10']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

test('on the 1st each partner with an email gets last month’s statement, once', function () {
    Mail::fake();
    CarbonImmutable::setTestNow('2026-12-01 07:00:00');
    $books = singleBooks();
    $books->aarav->update(['email' => 'aarav@example.com']);

    $this->artisan('coffer:partner-statements')->assertSuccessful();
    $this->artisan('coffer:partner-statements')->assertSuccessful();

    Mail::assertQueued(PartnerStatementMail::class, fn (PartnerStatementMail $m) => $m->hasTo('aarav@example.com') && $m->month === '2026-11');
    Mail::assertQueuedCount(1);
});
