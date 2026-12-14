<?php

use App\Enums\AttendanceStatus;
use App\Enums\UserRole;
use App\Features\CalendarFeeds;
use App\Features\ConcertDayRehearsals;
use App\Features\DashboardNotices;
use App\Features\RehearsalEnsembles;
use App\Models\Attendance;
use App\Models\DressCode;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\User;
use App\Support\ICalendar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

function enable_calendar_feeds(string ...$flags): void
{
    config(['app.readererer_feature_flags' => collect([CalendarFeeds::class, ...$flags])->mapWithKeys(fn (string $flag) => [$flag => ['enabled' => true]])->all()]);
    Feature::flushCache();
}

/** The feed with its folded lines joined back up and its escaped commas restored. */
function calendar_feed(string $url): string
{
    $response = test()->get($url)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=utf-8');

    return str_replace(["\r\n ", '\,'], ['', ','], $response->getContent());
}

function reply(User $member, $termDate, Ensemble $ensemble, AttendanceStatus $status): void
{
    Attendance::create(['user_id' => $member->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => $status, 'edit_user_id' => $member->id, 'edit_ip' => '127.0.0.1']);
}

test('an ensemble feed lists its rehearsals and concerts with their details, and the arrival and rehearsal before a concert', function () {
    enable_calendar_feeds(ConcertDayRehearsals::class);
    $ensemble = Ensemble::factory()->create(['name' => 'Wind Band', 'short_name' => null]);
    $other = Ensemble::factory()->create(['name' => 'Big Band', 'short_name' => null]);
    $rehearsal = make_term_date($term = Term::factory()->create());
    $concert = make_term_date($term, $ensemble);
    $concert->update(['arrival_time' => '18:00', 'rehearsal_start_time' => '18:15', 'rehearsal_end_time' => '18:45', 'dress_code_id' => DressCode::factory()->create(['name' => 'All black'])->id, 'concert_order' => 'March, Waltz']);
    $otherConcert = make_term_date($term, $other);
    $hidden = make_term_date(Term::factory()->create(['hidden' => true]));

    $feed = calendar_feed(calendar_feed_url($ensemble->sharedLogin()));

    expect($feed)
        ->toContain('X-WR-CALNAME:'.config('app.name').': Wind Band')
        ->toContain("UID:term-date-{$rehearsal->id}-ensemble-{$ensemble->id}@")
        ->toContain('SUMMARY:Rehearsal')
        ->toContain('SUMMARY:Concert (Wind Band)')
        ->toContain('SUMMARY:Arrival for Concert (Wind Band)')
        ->toContain('SUMMARY:Rehearsal before Concert (Wind Band)')
        ->toContain('DTSTART:'.$concert->start_datetime->copy()->setTime(18, 15)->utc()->format('Ymd\THis\Z'))
        ->toContain('DTEND:'.$concert->start_datetime->copy()->setTime(18, 45)->utc()->format('Ymd\THis\Z'))
        ->toContain('Dress code: All black')
        ->toContain('Concert order:\nMarch, Waltz')
        ->toContain('Update your reply: '.route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term]).'#date-'.$concert->id)
        ->toContain('URL:'.route('term-dates.show', $concert))
        ->not->toContain("term-date-{$otherConcert->id}-")
        ->not->toContain("term-date-{$hidden->id}-");
});

test('a member\'s feed covers all their ensembles and starts each title with their latest reply', function () {
    enable_calendar_feeds();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $wind = Ensemble::factory()->create(['short_name' => 'WB']));
    join_ensemble($member, $big = Ensemble::factory()->create(['short_name' => 'BB']));
    $rehearsal = make_term_date($term = Term::factory()->create());
    $concert = make_term_date($term, $big);
    reply($member, $rehearsal, $wind, AttendanceStatus::NotAttending);
    reply($member, $rehearsal, $wind, AttendanceStatus::Attending);
    reply($member, $concert, $big, AttendanceStatus::NotAttending);

    $feed = calendar_feed(calendar_feed_url($member));

    expect($feed)
        ->toContain('SUMMARY:Attending: Rehearsal (WB)')
        ->toContain('SUMMARY:No reply: Rehearsal (BB)')
        ->toContain(route('attendance.poll.show', ['ensemble' => $big, 'term' => $term]).'#date-'.$rehearsal->id)
        ->toContain(route('attendance.poll.show', ['ensemble' => $wind, 'term' => $term]).'#date-'.$rehearsal->id)
        ->toContain('SUMMARY:Not attending: Concert (BB)'."\r\n")
        ->not->toContain('Concert (BB) (');
});

test('a rehearsal is left out of the feeds of ensembles it excludes, and its title names them', function () {
    enable_calendar_feeds(RehearsalEnsembles::class);
    $wind = Ensemble::factory()->create(['short_name' => 'WB']);
    $big = Ensemble::factory()->create(['short_name' => 'BB']);
    $rehearsal = make_term_date();
    $rehearsal->excluded_ensembles()->attach($big);

    expect(calendar_feed(calendar_feed_url($wind->sharedLogin())))->toContain('SUMMARY:Rehearsal (without BB)')
        ->and(calendar_feed(calendar_feed_url($big->sharedLogin())))->not->toContain("term-date-{$rehearsal->id}-");
});

test('a feed link is a random token that stays the same, and anything else is not found', function () {
    enable_calendar_feeds();
    $member = make_user(UserRole::Member);
    $url = calendar_feed_url($member);

    expect($url)->toMatch('#/calendar/[0-9a-f-]{36}\.ics$#')
        ->and(calendar_feed_url($member->fresh()))->toBe($url)
        ->and(calendar_feed_url(make_user(UserRole::Member)))->not->toBe($url);
    $this->get('/calendar/'.Str::uuid().'.ics')->assertNotFound();
    $this->get(calendar_feed_url(make_user(UserRole::Ensemble, ['email' => null])))->assertNotFound();
    $this->get(calendar_feed_url($login = Ensemble::factory()->create()->sharedLogin()))->assertOk();
    expect(calendar_feed_url($login))->not->toBe($url);
    $this->get('/calendar/'.$member->id.'.ics')->assertNotFound();
});

test('a feed request starts no session and sets no cookie, whether it is found or not', function () {
    enable_calendar_feeds();
    $url = calendar_feed_url(make_user(UserRole::Member));
    config(['session.driver' => 'database']);

    foreach ([$this->get($url)->assertOk(), $this->get('/calendar/'.Str::uuid().'.ics')->assertNotFound()] as $response) {
        expect($response->headers->getCookies())->toBe([]);
    }
    expect(DB::table('sessions')->count())->toBe(0);
});

test('feeds are not found while the flag is off', function () {
    $url = calendar_feed_url(Ensemble::factory()->create()->sharedLogin());

    $this->get($url)->assertNotFound();
});

test('members see their own feed on the dashboard, and shared logins their ensemble\'s', function () {
    enable_calendar_feeds(DashboardNotices::class);
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble = Ensemble::factory()->create());
    $login = make_user(UserRole::Ensemble, ['email' => null]);
    join_ensemble($login, $ensemble);

    $this->actingAs(make_user(UserRole::Member))->get('/dashboard')->assertDontSee('Add your rehearsals and concerts to your calendar');
    $this->actingAs($member)->get('/dashboard')
        ->assertSee('Add your rehearsals and concerts to your calendar')
        ->assertSee(calendar_feed_url($member->fresh()), false)
        ->assertSee('calendar.google.com', false);
    $this->actingAs($login)->get('/dashboard')
        ->assertSee(calendar_feed_url($login->fresh()), false)
        ->assertDontSee(calendar_feed_url($member->fresh()), false);
    $this->actingAs(make_user(UserRole::Admin))->get(route('ensembles.show', $ensemble))
        ->assertSee(calendar_feed_url($login->fresh()), false);
});

test('long lines are folded at 75 octets without splitting a character', function () {
    $ics = ICalendar::render('Feed', [[
        'uid' => 'one', 'summary' => str_repeat('é', 100).'; a, b', 'start' => now(), 'end' => now(),
    ]]);

    foreach (explode("\r\n", $ics) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75)->and(mb_check_encoding($line, 'UTF-8'))->toBeTrue();
    }
    expect(str_replace("\r\n ", '', $ics))->toContain('SUMMARY:'.str_repeat('é', 100).'\; a\, b');
});
