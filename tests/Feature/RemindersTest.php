<?php

use App\Contracts\EmailSender;
use App\Enums\AttendanceStatus;
use App\Enums\UserRole;
use App\Features\RosterReminderTime;
use App\Mail\AttendanceChangedMail;
use App\Mail\AttendanceListMail;
use App\Mail\SetupReminderMail;
use App\Mail\VanDriverReminderMail;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Services\AttendanceFollowUps;
use App\Services\EmailSenders\SmtpEmailSender;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;

function make_term_date_in(int $hours, array $attributes = []): TermDate
{
    return TermDate::factory()->create(array_merge([
        'term_id' => Term::factory(),
        'start_datetime' => now()->addHours($hours),
        'end_datetime' => now()->addHours($hours + 2),
    ], $attributes));
}

function post_poll(Ensemble $ensemble, TermDate $termDate, $member, AttendanceStatus $status): TestResponse
{
    return test()->post(
        route('attendance.poll.store', ['ensemble' => $ensemble->slug, 'term' => $termDate->term->slug]),
        ["status-t{$termDate->id}m$member->id" => $status->value]
    );
}

beforeEach(function () {
    Mail::fake();
    config(['app.readererer_reminder_minutes' => 24 * 60]);
});

test('reminders go out once for dates within the reminder time', function () {
    $ensemble = Ensemble::factory()->create();
    $admin = make_user(UserRole::Member, ['setup_groups' => []]);
    $ensemble->admins()->attach($admin->id);
    $setupGroup = SetupGroup::factory()->create();
    $setupMember = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $driver = make_user(UserRole::Member, ['setup_groups' => []]);

    $soon = make_term_date_in(12, ['setup_group_id' => $setupGroup->id, 'van_driver_id' => $driver->id]);
    make_term_date_in(48);

    $this->artisan('reminders:send')->assertSuccessful();
    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSentCount(3);
    Mail::assertSent(AttendanceListMail::class, fn ($mail) => $mail->hasTo($admin->email) && $mail->termDate->is($soon));
    Mail::assertSent(SetupReminderMail::class, fn ($mail) => $mail->hasTo($setupMember->email));
    Mail::assertSent(VanDriverReminderMail::class, fn ($mail) => $mail->hasTo($driver->email));
});

test('a killed run holds back the next reminders for ten minutes at most', function () {
    $event = collect(app(Schedule::class)->events())->firstWhere('description', 'reminders:send');

    expect($event->withoutOverlapping)->toBeTrue()->and($event->expiresAt)->toBe(10);
});

test('an attendance list sent by hand before the reminder time does not stop the automatic one', function () {
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    $termDate = make_term_date_in(12);

    $this->travel(-2)->days();
    $this->actingAs(make_user(UserRole::Admin))->post(route('term-dates.send-attendance-list', $termDate));
    $this->travelBack();

    $this->artisan('reminders:send');

    Mail::assertSentCount(2);
});

test('no reminders are sent when the reminder time is turned off', function () {
    config(['app.readererer_reminder_minutes' => 0]);
    Ensemble::factory()->create()->admins()->attach(make_user(UserRole::Member)->id);
    make_term_date_in(1);

    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertNothingSent();
});

test('a locked poll keeps members from changing replies after the reminder time', function () {
    config(['app.readererer_after_reminders' => 'lock']);
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);
    $soon = make_term_date_in(12);
    $later = make_term_date_in(48, ['term_id' => $soon->term_id]);

    $this->actingAs($member)
        ->get(route('attendance.poll.show', ['ensemble' => $ensemble->slug, 'term' => $soon->term->slug]))
        ->assertSee("Replies close when a date's reminders are sent.")
        ->assertSee('disabled', false);

    post_poll($ensemble, $soon, $member, AttendanceStatus::NotAttending);
    post_poll($ensemble, $later, $member, AttendanceStatus::NotAttending);

    expect(Attendance::pluck('term_date_id')->all())->toBe([$later->id]);

    $this->actingAs(make_user(UserRole::Moderator));
    post_poll($ensemble, $soon, $member, AttendanceStatus::NotAttending);

    expect(Attendance::where('term_date_id', $soon->id)->exists())->toBeTrue();
});

test('changes after the reminder time are emailed to that ensemble\'s admins when follow-ups are on', function () {
    config(['app.readererer_after_reminders' => 'follow_up']);
    $ensemble = Ensemble::factory()->create();
    $admin = make_user(UserRole::Member);
    $ensemble->admins()->attach($admin->id);
    Ensemble::factory()->create()->admins()->attach(make_user(UserRole::Member)->id);
    $member = make_user(UserRole::Member, ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    join_ensemble($member, $ensemble);
    $soon = make_term_date_in(12);
    $later = make_term_date_in(48, ['term_id' => $soon->term_id]);

    $this->actingAs($member);
    post_poll($ensemble, $later, $member, AttendanceStatus::NotAttending);
    post_poll($ensemble, $soon, $member, AttendanceStatus::Attending);
    post_poll($ensemble, $soon, $member, AttendanceStatus::Attending);

    Mail::assertSentCount(1);
    Mail::assertSent(AttendanceChangedMail::class, fn ($mail) => $mail->hasTo($admin->email)
        && $mail->termDate->is($soon)
        && $mail->changes === [['name' => $member->name, 'from' => 'Unknown', 'to' => 'Attending']]);
});

test('a reply that repeats the latest one is not saved again', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);
    $termDate = make_term_date_in(48);

    $this->actingAs($member);
    post_poll($ensemble, $termDate, $member, AttendanceStatus::Attending);
    post_poll($ensemble, $termDate, $member, AttendanceStatus::Attending);
    expect(Attendance::count())->toBe(1);

    post_poll($ensemble, $termDate, $member, AttendanceStatus::NotAttending);
    post_poll($ensemble, $termDate, $member, AttendanceStatus::Attending);
    expect(Attendance::count())->toBe(3);
});

test('changes to a date\'s replies email the ensemble\'s admins at most once every 15 minutes, then send the ones held back', function () {
    config(['app.readererer_allow_change_to_unknown' => true, 'app.readererer_after_reminders' => 'follow_up', 'app.readererer_reminder_minutes' => 24 * 60]);
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    [$ada, $bob, $cy] = collect(range(1, 3))->map(function () use ($ensemble) {
        $member = make_user(UserRole::Member);
        join_ensemble($member, $ensemble);

        return $member;
    })->all();
    $soon = make_term_date_in(12);

    $this->actingAs(make_user(UserRole::Moderator));
    post_poll($ensemble, $soon, $ada, AttendanceStatus::Attending);
    post_poll($ensemble, $soon, $bob, AttendanceStatus::Attending);
    post_poll($ensemble, $soon, $bob, AttendanceStatus::NotAttending);
    post_poll($ensemble, $soon, $cy, AttendanceStatus::Attending);
    post_poll($ensemble, $soon, $cy, AttendanceStatus::Unknown);
    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSent(AttendanceChangedMail::class, 1);

    $this->travel(16)->minutes();
    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSent(AttendanceChangedMail::class, 2);
    Mail::assertSent(AttendanceChangedMail::class, fn ($mail) => $mail->changes === [['name' => $bob->name, 'from' => 'Unknown', 'to' => 'Not attending']]);

    $this->travel(16)->minutes();
    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSent(AttendanceChangedMail::class, 2);
});

test('changes whose email reached no one are sent again, merged with those made meanwhile', function () {
    config(['app.readererer_after_reminders' => 'follow_up']);
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    [$ada, $bob] = collect(range(1, 2))->map(function () use ($ensemble) {
        $member = make_user(UserRole::Member);
        join_ensemble($member, $ensemble);

        return $member;
    })->all();
    $soon = make_term_date_in(12);

    app()->bind(EmailSender::class, fn () => new class(fn () => app(AttendanceFollowUps::class)->record($soon, $ensemble, $ada, AttendanceStatus::Attending, AttendanceStatus::NotAttending)) implements EmailSender
    {
        public function __construct(private readonly Closure $meanwhile) {}

        public function send(User $recipient, Mailable $mailable): void
        {
            ($this->meanwhile)();

            throw new RuntimeException('SMTP down');
        }
    });
    $this->actingAs(make_user(UserRole::Moderator))->post(route('attendance.poll.store', ['ensemble' => $ensemble, 'term' => $soon->term]), [
        "status-t{$soon->id}m$ada->id" => AttendanceStatus::Attending->value,
        "status-t{$soon->id}m$bob->id" => AttendanceStatus::Attending->value,
    ]);

    app()->bind(EmailSender::class, SmtpEmailSender::class);
    $this->artisan('reminders:send')->assertSuccessful();
    Mail::assertNotSent(AttendanceChangedMail::class);

    $this->travel(16)->minutes();
    $this->artisan('reminders:send')->assertSuccessful();
    $this->travel(16)->minutes();
    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSent(AttendanceChangedMail::class, 1);
    Mail::assertSent(AttendanceChangedMail::class, fn ($mail) => $mail->changes === [
        ['name' => $ada->name, 'from' => 'Unknown', 'to' => 'Not attending'],
        ['name' => $bob->name, 'from' => 'Unknown', 'to' => 'Attending'],
    ]);
});

test('the attendance changed email renders', function () {
    $termDate = make_term_date_in(12);
    $ensemble = Ensemble::factory()->create(['name' => 'Wind Band']);

    $html = new AttendanceChangedMail($termDate, $ensemble, [['name' => 'Ada Lovelace', 'from' => 'Attending', 'to' => 'Not attending']])->render();

    expect($html)->toContain('Wind Band')->toContain('Ada Lovelace')->toContain('Not attending (was Attending)');
});

test('concerts can have their own reminder time', function () {
    config(['app.readererer_concert_reminders' => 'custom', 'app.readererer_concert_reminder_minutes' => 72 * 60]);
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    $concert = make_term_date_in(48);
    $concert->concert_ensembles()->attach($ensemble->id);
    make_term_date_in(48);

    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSentCount(1);
    Mail::assertSent(AttendanceListMail::class, fn ($mail) => $mail->termDate->is($concert));
});

test('concert and rehearsal reminders are each sent only when their own mode allows it', function (int $rehearsal, string $mode, int $custom, bool $rehearsalSent, bool $concertSent) {
    config(['app.readererer_reminder_minutes' => $rehearsal, 'app.readererer_concert_reminders' => $mode, 'app.readererer_concert_reminder_minutes' => $custom]);
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    $concert = make_term_date_in(48);
    $concert->concert_ensembles()->attach($ensemble->id);
    $rehearsalDate = make_term_date_in(48);

    $this->artisan('reminders:send')->assertSuccessful();

    $sentFor = fn (TermDate $date) => Mail::sent(AttendanceListMail::class, fn ($mail) => $mail->termDate->is($date))->isNotEmpty();
    expect($sentFor($rehearsalDate))->toBe($rehearsalSent)->and($sentFor($concert))->toBe($concertSent);
})->with([
    'same with rehearsals on' => [72 * 60, 'same', 0, true, true],
    'same with rehearsals off' => [0, 'same', 72 * 60, false, false],
    'off with rehearsals on' => [72 * 60, 'off', 0, true, false],
    'custom with rehearsals on' => [72 * 60, 'custom', 24 * 60, true, false],
    'custom with rehearsals off' => [0, 'custom', 72 * 60, false, true],
    'custom longer than rehearsals' => [24 * 60, 'custom', 72 * 60, false, true],
]);

test('the window ignores a lead time that is off', function () {
    config(['app.readererer_reminder_minutes' => 60, 'app.readererer_concert_reminders' => 'off', 'app.readererer_concert_reminder_minutes' => 72 * 60]);
    expect(max(TermDate::reminderMinutes(false), TermDate::reminderMinutes(true)))->toBe(60);

    config(['app.readererer_reminder_minutes' => 0, 'app.readererer_concert_reminders' => 'same']);
    expect(max(TermDate::reminderMinutes(false), TermDate::reminderMinutes(true)))->toBe(0);

    $this->artisan('reminders:send')->assertSuccessful();
    Mail::assertNothingSent();
});

test('the attendance list carries its ensemble\'s seating plan when it has one', function () {
    $seated = Ensemble::factory()->create(['name' => 'Wind Band']);
    join_ensemble(make_user(UserRole::Member), $seated, seatRow: 'A', seatColumn: 1);
    $unseated = Ensemble::factory()->create(['name' => 'Choir']);
    join_ensemble(make_user(UserRole::Member), $unseated);
    $termDate = make_term_date_in(12);

    $attachments = new AttendanceListMail($termDate, $seated)->attachments();

    expect(new AttendanceListMail($termDate, $unseated)->attachments())->toBeEmpty()
        ->and($attachments)->toHaveCount(1)
        ->and($attachments[0]->as)->toBe('Seating plan - Wind Band.pdf')
        ->and($attachments[0]->mime)->toBe('application/pdf');
});

test('rendering the attendance list for a preview builds no seating plans', function () {
    $seated = Ensemble::factory()->create();
    join_ensemble(make_user(UserRole::Member), $seated, seatRow: 'A', seatColumn: 1);
    $mail = new AttendanceListMail(make_term_date_in(12), $seated);

    $mail->render();

    expect($mail->rawAttachments)->toBeEmpty()
        ->and($mail->attachments())->toHaveCount(1);
});

test('a reminder that failed for every recipient is sent again on the next run', function () {
    Ensemble::factory()->create()->admins()->attach(make_user(UserRole::Member)->id);
    make_term_date_in(12);

    app()->bind(EmailSender::class, fn () => new class implements EmailSender
    {
        public function send(User $recipient, Mailable $mailable): void
        {
            throw new RuntimeException('Mail server unreachable');
        }
    });
    $this->artisan('reminders:send')->assertSuccessful();
    Mail::assertNothingSent();

    app()->bind(EmailSender::class, SmtpEmailSender::class);
    $this->travel(16)->minutes();
    $this->artisan('reminders:send')->assertSuccessful();
    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSent(AttendanceListMail::class, 1);
});

function render_attendance_list(TermDate $termDate, Ensemble $ensemble): string
{
    return new AttendanceListMail($termDate, $ensemble)->render();
}

test('the attendance list shows members with no reply as attending when attending is assumed', function () {
    $ensemble = Ensemble::factory()->create();
    $silent = make_user(UserRole::Member, ['first_name' => 'Silent', 'last_name' => 'Sam']);
    $replied = make_user(UserRole::Member, ['first_name' => 'Absent', 'last_name' => 'Abby']);
    $family = InstrumentFamily::factory()->create();
    $ensemble->users()->attach([$silent->id => ['instrument_family_id' => $family->id], $replied->id => ['instrument_family_id' => $family->id]]);
    $termDate = make_term_date_in(12);
    Attendance::factory()->create(['user_id' => $replied->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => AttendanceStatus::NotAttending]);

    config(['app.readererer_assume_attending' => true]);
    $html = render_attendance_list($termDate, $ensemble);

    expect($html)->toMatch('/>Attending \(1\)<\/h2>.*Silent Sam.*>Not attending \(1\)<\/h2>.*Absent Abby/s')
        ->not->toContain('Not yet responded');

    config(['app.readererer_assume_attending' => false]);
    $html = render_attendance_list($termDate, $ensemble);

    expect($html)->toMatch('/>Not yet responded \(1\)<\/h2>.*Silent Sam/s');
});

test('failing reminder emails back off and stop after three attempts', function () {
    app()->bind(EmailSender::class, fn () => new class implements EmailSender
    {
        public function send(User $recipient, Mailable $mailable): void
        {
            throw new RuntimeException('SMTP down');
        }
    });
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    $termDate = make_term_date_in(12);

    $this->artisan('reminders:send')->assertSuccessful();
    $this->artisan('reminders:send')->assertSuccessful();
    expect($termDate->email_logs()->count())->toBe(1);

    foreach ([1, 2, 3] as $_) {
        $this->travel(16)->minutes();
        $this->artisan('reminders:send')->assertSuccessful();
    }

    expect($termDate->email_logs()->count())->toBe(3);
});

test('each ensemble\'s attendance list reminder is sent and retried on its own', function () {
    [$wind, $brass] = Ensemble::factory()->count(2)->create()->all();
    $wind->admins()->attach(make_user(UserRole::Member)->id);
    $brassAdmin = make_user(UserRole::Member);
    $brass->admins()->attach($brassAdmin->id);
    make_term_date_in(12);

    app()->bind(EmailSender::class, fn () => new class($brassAdmin) extends SmtpEmailSender
    {
        public function __construct(private readonly User $failing) {}

        public function send(User $recipient, Mailable $mailable): void
        {
            throw_if($recipient->is($this->failing), new RuntimeException('Mail server unreachable'));
            parent::send($recipient, $mailable);
        }
    });
    $this->artisan('reminders:send')->assertSuccessful();

    app()->bind(EmailSender::class, SmtpEmailSender::class);
    $this->travel(16)->minutes();
    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSent(AttendanceListMail::class, 2);
    Mail::assertSent(AttendanceListMail::class, fn ($mail) => $mail->ensemble->is($wind));
    Mail::assertSent(AttendanceListMail::class, fn ($mail) => $mail->ensemble->is($brass) && $mail->hasTo($brassAdmin->email));
});

test('with RosterReminderTime on, setup and van driver reminders go out at the set time the day before', function () {
    config(['app.readererer_feature_flags.'.RosterReminderTime::class => ['enabled' => true], 'app.readererer_reminder_minutes' => 2 * 60]);
    Feature::flushCache();
    $this->travelTo(Carbon::parse('2027-01-09 18:59'));
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user(UserRole::Member)->id);
    $setupGroup = SetupGroup::factory()->create();
    make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $driver = make_user(UserRole::Member, ['setup_groups' => []]);
    make_term_date_in(0, ['start_datetime' => '2027-01-10 14:00', 'end_datetime' => '2027-01-10 16:00', 'setup_group_id' => $setupGroup->id, 'van_driver_id' => $driver->id]);

    $this->artisan('reminders:send');
    Mail::assertNothingSent();

    $this->travelTo(Carbon::parse('2027-01-09 19:01'));
    $this->artisan('reminders:send');
    $this->artisan('reminders:send');
    Mail::assertSentCount(2);
    Mail::assertSent(SetupReminderMail::class);
    Mail::assertSent(VanDriverReminderMail::class);

    $this->travelTo(Carbon::parse('2027-01-10 12:01'));
    $this->artisan('reminders:send');
    Mail::assertSentCount(3);
    Mail::assertSent(AttendanceListMail::class);
});

test('limiting RosterReminderTime to roles or ensembles does not stop it applying to the reminders', function () {
    $this->travelTo(Carbon::parse('2026-10-05 12:00'));
    $termDate = make_term_date_in(48);

    config(['app.readererer_feature_flags' => [RosterReminderTime::class => ['enabled' => true, 'roles' => [UserRole::Admin->value], 'ensembles' => [Ensemble::factory()->create()->id]]]]);
    Feature::flushCache();
    expect($termDate->rosterRemindersDueAt()->toDateTimeString())->toBe('2026-10-06 19:00:00');

    config(['app.readererer_feature_flags' => [RosterReminderTime::class => ['enabled' => true, 'starts_at' => '2026-10-06T09:00']]]);
    Feature::flushCache();
    expect($termDate->rosterRemindersDueAt()->toDateTimeString())->toBe('2026-10-06 12:00:00');
});

test('with RosterReminderTime on, no setup reminder goes out while reminders are off', function () {
    config(['app.readererer_feature_flags.'.RosterReminderTime::class => ['enabled' => true], 'app.readererer_reminder_minutes' => 0]);
    Feature::flushCache();
    $setupGroup = SetupGroup::factory()->create();
    make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    make_term_date_in(12, ['setup_group_id' => $setupGroup->id]);

    $this->artisan('reminders:send');

    Mail::assertNothingSent();
});
