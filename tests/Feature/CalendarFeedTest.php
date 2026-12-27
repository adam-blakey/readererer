<?php

use App\Enums\AttendanceStatus;
use App\Enums\UserRole;
use App\Features\ReplaceableCalendarLinks;
use App\Models\Attendance;
use App\Models\DressCode;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\User;
use App\Support\ICalendar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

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
    $wind = Ensemble::factory()->create(['short_name' => 'WB']);
    $big = Ensemble::factory()->create(['short_name' => 'BB']);
    $rehearsal = make_term_date();
    $rehearsal->excluded_ensembles()->attach($big);

    expect(calendar_feed(calendar_feed_url($wind->sharedLogin())))->toContain('SUMMARY:Rehearsal (without BB)')
        ->and(calendar_feed(calendar_feed_url($big->sharedLogin())))->not->toContain("term-date-{$rehearsal->id}-");
});

test('a feed link is a random token that stays the same, and anything else is not found', function () {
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
    $url = calendar_feed_url(make_user(UserRole::Member));
    config(['session.driver' => 'database']);

    foreach ([$this->get($url)->assertOk(), $this->get('/calendar/'.Str::uuid().'.ics')->assertNotFound()] as $response) {
        expect($response->headers->getCookies())->toBe([]);
    }
    expect(DB::table('sessions')->count())->toBe(0);
});

test('a feed opens in a browser that is remembered but has no session', function () {
    $member = make_user(UserRole::Member);
    $url = calendar_feed_url($member);
    $member->refresh();

    $this->withCookie(auth()->guard()->getRecallerName(), "{$member->id}|{$member->remember_token}|{$member->password}")
        ->get($url)
        ->assertOk();
});

test('members see their own feed on the dashboard, and shared logins their ensemble\'s', function () {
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

function allow_replacing_calendar_links(): void
{
    config(['app.readererer_feature_flags.'.ReplaceableCalendarLinks::class => ['enabled' => true]]);
    Feature::flushCache();
}

test('members replace their own calendar link, which stops the old one, but not another member\'s', function () {
    allow_replacing_calendar_links();
    $member = make_user(UserRole::Member);
    join_ensemble($member, Ensemble::factory()->create());
    $old = calendar_feed_url($member);

    $this->actingAs(make_user(UserRole::Admin))->put(route('users.calendar-link.replace', $member))->assertForbidden();
    $this->get($old)->assertOk();

    $this->actingAs($member)->get('/dashboard')->assertSee('Replace link');
    $this->from('/dashboard')->put(route('users.calendar-link.replace', $member))->assertRedirect('/dashboard')->assertSessionHas('status');
    $this->actingAs($member->fresh())->get('/dashboard')
        ->assertDontSee($old, false)
        ->assertSee($new = calendar_feed_url($member->fresh()), false);
    $this->get($old)->assertNotFound();
    $this->get($new)->assertOk();
});

test('an ensemble\'s calendar link is replaced by those who may edit it, not by its shared login', function () {
    allow_replacing_calendar_links();
    $ensemble = Ensemble::factory()->create();
    $login = $ensemble->sharedLogin();
    $old = calendar_feed_url($login);

    $this->actingAs($login)->get(route('ensembles.show', $ensemble))->assertSee($old, false)->assertDontSee('Replace link');
    $this->put(route('users.calendar-link.replace', $login))->assertForbidden();

    $this->actingAs(make_user(UserRole::Admin))->get(route('ensembles.show', $ensemble))->assertSee('Replace link');
    $this->put(route('users.calendar-link.replace', $login))->assertRedirect();
    $this->get($old)->assertNotFound();
});

test('calendar links cannot be replaced while the feature flag is off', function () {
    $member = make_user(UserRole::Member);
    join_ensemble($member, Ensemble::factory()->create());
    $url = calendar_feed_url($member);

    $this->actingAs($member)->get('/dashboard')->assertDontSee('Replace link');
    $this->put(route('users.calendar-link.replace', $member))->assertBadRequest();
    expect(calendar_feed_url($member->fresh()))->toBe($url);
});
