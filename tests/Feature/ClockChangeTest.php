<?php

use App\Enums\UserRole;
use App\Mail\AttendanceListMail;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\TermDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->originalTimezone = date_default_timezone_get();
    config(['app.timezone' => 'Europe/London', 'app.readererer_reminder_minutes' => 180, 'app.readererer_concert_reminder_minutes' => null]);
    date_default_timezone_set('Europe/London');
});

afterEach(function () {
    $this->travelBack();
    date_default_timezone_set($this->originalTimezone);
});

function at_utc(string $utc): Carbon
{
    return Carbon::parse($utc, 'UTC')->setTimezone('Europe/London');
}

function date_stored(string $start, string $end, ?Term $term = null): TermDate
{
    return TermDate::forceCreate([
        'term_id' => ($term ?? Term::factory()->create())->id,
        'start_datetime' => $start,
        'end_datetime' => $end,
    ]);
}

test('reminders count real minutes before the date across the spring clock change', function () {
    $termDate = date_stored('2027-03-28 03:30', '2027-03-28 05:00');

    expect($termDate->start_datetime->utc()->format('H:i'))->toBe('02:30')
        ->and($termDate->remindersDueAt()->utc()->format('Y-m-d H:i'))->toBe('2027-03-27 23:30');
});

test('reminders count real minutes before the date across the autumn clock change', function () {
    $termDate = date_stored('2027-10-31 02:00', '2027-10-31 03:00');

    expect($termDate->remindersDueAt()->utc()->format('Y-m-d H:i'))->toBe('2027-10-30 23:00');
});

test('reminders:send sends at the reminder moment and not before, over both clock changes', function (string $start, string $end, string $dueUtc) {
    Mail::fake();
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    date_stored($start, $end);
    $due = Carbon::parse($dueUtc, 'UTC');

    $this->travelTo($due->copy()->subSecond()->setTimezone('Europe/London'));
    $this->artisan('reminders:send')->assertSuccessful();
    Mail::assertNothingSent();

    $this->travelTo($due->addSecond()->setTimezone('Europe/London'));
    $this->artisan('reminders:send')->assertSuccessful();
    Mail::assertSent(AttendanceListMail::class, 1);
})->with([
    'spring' => ['2027-03-28 03:30', '2027-03-28 05:00', '2027-03-27 23:30'],
    'autumn' => ['2027-10-31 02:00', '2027-10-31 03:00', '2027-10-30 23:00'],
]);

test('the register is due from the reminder time until midnight local time', function (string $start, string $end, string $dueUtc, string $endsUtc) {
    $termDate = date_stored($start, $end);

    $this->travelTo(at_utc($dueUtc)->subSecond());
    expect($termDate->isRegisterDue())->toBeFalse();

    $this->travelTo(at_utc($dueUtc));
    expect($termDate->isRegisterDue())->toBeTrue();

    $this->travelTo(at_utc($endsUtc));
    expect($termDate->isRegisterDue())->toBeTrue();

    $this->travelTo(at_utc($endsUtc)->addSecond());
    expect($termDate->isRegisterDue())->toBeFalse();
})->with([
    'spring' => ['2027-03-28 03:30', '2027-03-28 05:00', '2027-03-27 23:30:00', '2027-03-28 22:59:59'],
    'autumn' => ['2027-10-31 02:00', '2027-10-31 03:00', '2027-10-30 23:00:00', '2027-10-31 23:59:59'],
]);

test('a poll locks at the start of the date and at the reminder time on the clock change days', function (string $start, string $end, string $startUtc, string $dueUtc) {
    config(['app.readererer_after_reminders' => 'lock']);
    $termDate = date_stored($start, $end);
    $member = make_user(UserRole::Member);
    $moderator = make_user(UserRole::Moderator);

    $this->travelTo(at_utc($dueUtc)->subSecond());
    expect($termDate->isLockedFor($member))->toBeFalse();

    $this->travelTo(at_utc($dueUtc)->addSecond());
    expect($termDate->isLockedFor($member))->toBeTrue()
        ->and($termDate->isLockedFor($moderator))->toBeFalse();

    $this->travelTo(at_utc($startUtc)->subSecond());
    expect($termDate->isLockedFor($moderator))->toBeFalse();

    $this->travelTo(at_utc($startUtc)->addSecond());
    expect($termDate->isLockedFor($moderator))->toBeTrue();
})->with([
    'spring' => ['2027-03-28 03:30', '2027-03-28 05:00', '2027-03-28 02:30', '2027-03-27 23:30'],
    'autumn' => ['2027-10-31 02:00', '2027-10-31 03:00', '2027-10-31 02:00', '2027-10-30 23:00'],
]);

test('the dashboard lists the next rehearsal until it starts on the clock change days', function (string $start, string $end, string $startUtc) {
    $member = make_user(UserRole::Member);
    join_ensemble($member, Ensemble::factory()->create());
    $termDate = date_stored($start, $end);

    $this->travelTo(at_utc($startUtc)->subMinutes(30));
    $this->actingAs($member)->get('/dashboard')->assertOk()->assertViewHas('nextRehearsal', fn ($next) => $next?->is($termDate));

    $this->travelTo(at_utc($startUtc)->addMinute());
    $this->actingAs($member)->get('/dashboard')->assertOk()->assertViewHas('nextRehearsal', null);
})->with([
    'spring' => ['2027-03-28 03:30', '2027-03-28 05:00', '2027-03-28 02:30'],
    'autumn' => ['2027-10-31 02:00', '2027-10-31 03:00', '2027-10-31 02:00'],
]);

test('the calendar feed writes UTC times either side of the clock changes', function () {
    $this->travelTo(at_utc('2027-03-01 12:00'));
    $ensemble = Ensemble::factory()->create();
    $term = Term::factory()->create();
    date_stored('2027-03-27 19:00', '2027-03-27 21:00', $term);
    date_stored('2027-03-28 03:30', '2027-03-28 05:00', $term);
    date_stored('2027-10-30 19:00', '2027-10-30 21:00', $term);
    date_stored('2027-10-31 19:00', '2027-10-31 21:00', $term);

    $feed = $this->get(calendar_feed_url($ensemble->sharedLogin()))->assertOk()->getContent();

    expect($feed)
        ->toContain('DTSTART:20270327T190000Z', 'DTEND:20270327T210000Z')
        ->toContain('DTSTART:20270328T023000Z', 'DTEND:20270328T040000Z')
        ->toContain('DTSTART:20271030T180000Z', 'DTEND:20271030T200000Z')
        ->toContain('DTSTART:20271031T190000Z', 'DTEND:20271031T210000Z');
});

function save_term_date_at(array $start): TermDate
{
    $admin = make_user(UserRole::Admin);
    $term = Term::factory()->create();

    test()->actingAs($admin)->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [['start_datetime' => $start, 'end_datetime' => ['date' => $start['date'], 'time' => '23:00'], 'type' => 'rehearsal']],
    ])->assertSessionHasNoErrors();

    return $term->term_dates()->sole();
}

test('a time that does not exist on the spring change is saved an hour later', function () {
    $termDate = save_term_date_at(['date' => '2027-03-28', 'time' => '01:30']);

    expect(DB::table('term_dates')->value('start_datetime'))->toStartWith('2027-03-28 02:30')
        ->and($termDate->start_datetime->format('Y-m-d H:i'))->toBe('2027-03-28 02:30')
        ->and($termDate->start_datetime->utc()->format('H:i'))->toBe('01:30');
});

test('a time that happens twice on the autumn change is saved as entered and read as the second occurrence', function () {
    $termDate = save_term_date_at(['date' => '2027-10-31', 'time' => '01:30']);

    expect(DB::table('term_dates')->value('start_datetime'))->toStartWith('2027-10-31 01:30')
        ->and($termDate->start_datetime->format('Y-m-d H:i'))->toBe('2027-10-31 01:30')
        ->and($termDate->start_datetime->utc()->format('H:i'))->toBe('01:30');
});
