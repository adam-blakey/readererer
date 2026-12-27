<?php

use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Mail\AttendanceListMail;
use App\Mail\RosterChangedMail;
use App\Mail\SetupReminderMail;
use App\Mail\VanDriverDatesChangedMail;
use App\Mail\VanDriverReminderMail;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use Illuminate\Support\Facades\Mail;

function make_notification_term_date(array $attributes = [], Ensemble ...$concertEnsembles): TermDate
{
    $term = Term::factory()->create();

    $termDate = TermDate::forceCreate(array_merge([
        'term_id' => $term->id,
        'start_datetime' => now()->subMonths(6)->setTime(19, 0),
        'end_datetime' => now()->subMonths(6)->setTime(21, 0),
    ], $attributes));
    $termDate->concert_ensembles()->attach(array_map(fn (Ensemble $ensemble) => $ensemble->id, $concertEnsembles));

    return $termDate;
}

test('an admin can send the attendance list for a concert date to the ensemble admins', function () {
    Mail::fake();

    $ensemble = Ensemble::factory()->create();
    $admin = make_user(UserRole::Member);
    $ensemble->admins()->attach($admin->id);

    $termDate = make_notification_term_date([], $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-attendance-list', $termDate))
        ->assertRedirect();

    Mail::assertSent(AttendanceListMail::class, fn ($mail) => $mail->hasTo($admin->email));

    $log = EmailLog::where('term_date_id', $termDate->id)->first();
    expect($log)->not->toBeNull();
    expect($log->mailable_class)->toBe(AttendanceListMail::class);
    expect($log->status)->toBe(EmailStatus::Sent);
    expect($log->recipients)->toHaveCount(1);
    expect($log->recipients->first()->email)->toBe($admin->email);
});

test('each of a concert\'s ensembles gets its own attendance list, sent to its admins', function () {
    Mail::fake();

    [$wind, $brass, $strings] = Ensemble::factory()->count(3)->create()->all();
    $windPlayer = make_user(UserRole::Member);
    $brassPlayer = make_user(UserRole::Member);
    join_ensemble($windPlayer, $wind);
    join_ensemble($brassPlayer, $brass);
    $windAdmin = make_user(UserRole::Member);
    $brassAdmin = make_user(UserRole::Member);
    $stringsAdmin = make_user(UserRole::Member);
    $wind->admins()->attach([$windAdmin->id, $brassAdmin->id]);
    $brass->admins()->attach($brassAdmin->id);
    $strings->admins()->attach($stringsAdmin->id);

    $termDate = make_notification_term_date([], $wind, $brass);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-attendance-list', $termDate))
        ->assertRedirect();

    $recipients = fn (Ensemble $ensemble) => EmailLog::where('mailable_args->ensemble_id', $ensemble->id)->sole()->recipients->pluck('email')->sort()->values()->all();

    expect(EmailLog::count())->toBe(2)
        ->and($recipients($wind))->toBe(collect([$windAdmin->email, $brassAdmin->email])->sort()->values()->all())
        ->and($recipients($brass))->toBe([$brassAdmin->email]);
    Mail::assertSent(AttendanceListMail::class, fn ($mail) => $mail->ensemble->is($brass) && $mail->hasTo($brassAdmin->email)
        && str_contains($html = $mail->render(), $brassPlayer->name) && ! str_contains($html, $windPlayer->name));
    Mail::assertNotSent(AttendanceListMail::class, fn ($mail) => $mail->hasTo($stringsAdmin->email));
});

test('sending the attendance list with no ensemble admins is a no-op with a message', function () {
    Mail::fake();

    $ensemble = Ensemble::factory()->create();
    $termDate = make_notification_term_date([], $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-attendance-list', $termDate))
        ->assertRedirect()
        ->assertSessionHas('warning');

    Mail::assertNothingSent();
    expect(EmailLog::count())->toBe(0);
});

test('an admin can send a setup reminder to the setup group van drivers', function () {
    Mail::fake();

    $setupGroup = SetupGroup::factory()->create();
    // The factory assigns new users to a random setup group, so opt out explicitly.
    $driver = make_user(UserRole::Member, ['setup_groups' => []]);
    $setupGroup->van_drivers()->attach($driver->id);

    $termDate = make_notification_term_date(['setup_group_id' => $setupGroup->id]);

    $this->actingAs(make_user(UserRole::Admin, ['setup_groups' => []]))
        ->post(route('term-dates.send-setup-reminder', $termDate))
        ->assertRedirect();

    Mail::assertSent(SetupReminderMail::class, fn ($mail) => $mail->hasTo($driver->email));

    $log = EmailLog::where('term_date_id', $termDate->id)->first();
    expect($log)->not->toBeNull();
    expect($log->mailable_class)->toBe(SetupReminderMail::class);
    expect($log->recipients)->toHaveCount(1);
});

test('a setup reminder also goes to the setup group mailing list', function () {
    Mail::fake();

    $setupGroup = SetupGroup::factory()->create(['name' => 'Blue group', 'mailing_list_email' => 'Setup@example.org']);
    $member = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id], 'email' => 'setup@example.org']);
    $other = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $termDate = make_notification_term_date(['setup_group_id' => $setupGroup->id]);

    $this->actingAs(make_user(UserRole::Admin, ['setup_groups' => []]))
        ->post(route('term-dates.send-setup-reminder', $termDate));

    Mail::assertSentCount(2);
    Mail::assertSent(SetupReminderMail::class, fn ($mail) => $mail->hasTo($other->email));

    $member->update(['email' => 'someone@example.org']);
    $this->post(route('term-dates.send-setup-reminder', $termDate));

    Mail::assertSentCount(5);
    Mail::assertSent(SetupReminderMail::class, fn ($mail) => $mail->hasTo('Setup@example.org'));
    expect(EmailLog::latest('id')->first()->recipients->firstWhere('user_id', null))
        ->name->toBe('Blue group mailing list')
        ->email->toBe('Setup@example.org');
});

test('a setup reminder for a date with no setup group is a no-op', function () {
    Mail::fake();

    $termDate = make_notification_term_date();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-setup-reminder', $termDate))
        ->assertRedirect()
        ->assertSessionHas('warning');

    Mail::assertNothingSent();
    expect(EmailLog::count())->toBe(0);
});

test('ordinary members cannot send notifications', function () {
    Mail::fake();

    $ensemble = Ensemble::factory()->create();
    $termDate = make_notification_term_date([], $ensemble);

    $this->actingAs(make_user(UserRole::Member))
        ->post(route('term-dates.send-attendance-list', $termDate))
        ->assertForbidden();

    Mail::assertNothingSent();
});

test('guests are redirected to login when sending notifications', function () {
    $termDate = make_notification_term_date();

    $this->post(route('term-dates.send-setup-reminder', $termDate))
        ->assertRedirect('/login');
});

test('the upcoming rehearsals page lists sent emails in the history', function () {
    $termDate = make_notification_term_date();
    $log = EmailLog::create([
        'term_date_id' => $termDate->id,
        'mailable_class' => AttendanceListMail::class,
        'subject' => 'Attendance list — a rehearsal',
        'status' => EmailStatus::Sent,
    ]);
    $log->recipients()->create(['name' => 'Jane', 'email' => 'jane@example.com', 'status' => EmailStatus::Sent]);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('attendance.register.index', ['past' => 1]))
        ->assertOk()
        ->assertSee('Attendance list — a rehearsal')
        ->assertSee('Resend attendance list (1 previous)')
        ->assertDontSee('Send attendance list');
});

test('the registers page says send until that type of email has reached someone, and counts each send', function () {
    config(['app.readererer_setup_groups' => true, 'app.readererer_van_drivers' => true]);
    $setupGroup = SetupGroup::factory()->create();
    $setupGroup->van_drivers()->attach(make_user(UserRole::Member)->id);
    $termDate = make_notification_term_date(['setup_group_id' => $setupGroup->id, 'start_datetime' => now()->addWeek(), 'end_datetime' => now()->addWeek()->addHours(2)]);
    $admin = make_user(UserRole::Admin);
    $log = fn (string $mailable, EmailStatus ...$statuses) => tap(
        EmailLog::create(['term_date_id' => $termDate->id, 'mailable_class' => $mailable, 'subject' => 's', 'status' => EmailStatus::Pending]),
        fn (EmailLog $log) => collect($statuses)->each(fn ($status) => $log->recipients()->create(['name' => 'R', 'email' => 'r@example.com', 'status' => $status])),
    );

    $this->actingAs($admin)->get(route('attendance.register.index'))
        ->assertSee('Send attendance list')
        ->assertSee('Send setup reminder')
        ->assertSee('Send van driver reminder');

    $log(AttendanceListMail::class);
    $log(SetupReminderMail::class, EmailStatus::Failed);
    $log(VanDriverReminderMail::class, EmailStatus::Sent, EmailStatus::Failed);
    $log(VanDriverReminderMail::class, EmailStatus::Sent);

    $this->get(route('attendance.register.index'))
        ->assertSee('Send attendance list')
        ->assertSee('Send setup reminder')
        ->assertDontSee('Send van driver reminder')
        ->assertSee('Resend van driver reminder (2 previous)');
});

test('the attendance list email renders', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $termDate = make_notification_term_date([], $ensemble);

    $html = (new AttendanceListMail($termDate, $ensemble))->render();

    expect($html)->toContain('Attendance list');
    expect($html)->toContain($member->name);
});

test('the attendance list leaves out members with no instrument family, as the poll does', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    $settingUp = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);
    $settingUp->ensembles()->attach($ensemble->id);

    $html = (new AttendanceListMail(make_notification_term_date([], $ensemble), $ensemble))->render();

    expect($html)->toContain($member->name)->not->toContain($settingUp->name);
});

test('the setup reminder email renders', function () {
    $setupGroup = SetupGroup::factory()->create(['name' => 'Group A']);
    $termDate = make_notification_term_date(['setup_group_id' => $setupGroup->id]);

    $html = (new SetupReminderMail($termDate, $setupGroup))->render();

    expect($html)->toContain('Setup reminder');
    expect($html)->toContain('Group A');
});

test('an admin can send a van driver reminder to the assigned driver', function () {
    Mail::fake();

    $driver = make_user(UserRole::Member);
    $termDate = make_notification_term_date(['van_driver_id' => $driver->id]);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-van-driver-reminder', $termDate))
        ->assertRedirect();

    Mail::assertSent(VanDriverReminderMail::class, fn ($mail) => $mail->hasTo($driver->email));

    $log = EmailLog::where('term_date_id', $termDate->id)->first();
    expect($log)->not->toBeNull();
    expect($log->mailable_class)->toBe(VanDriverReminderMail::class);
    expect($log->status)->toBe(EmailStatus::Sent);
    expect($log->recipients)->toHaveCount(1);
    expect($log->recipients->first()->email)->toBe($driver->email);
});

test('a van driver reminder goes to the driver inferred from the setup group rotation', function () {
    Mail::fake();

    $setupGroup = SetupGroup::factory()->create();
    $driver = make_user(UserRole::Member);
    $setupGroup->van_drivers()->attach($driver->id);

    $termDate = make_notification_term_date(['setup_group_id' => $setupGroup->id, 'start_datetime' => now()->addWeek(), 'end_datetime' => now()->addWeek()->addHours(2)]);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-van-driver-reminder', $termDate))
        ->assertRedirect();

    Mail::assertSent(VanDriverReminderMail::class, fn ($mail) => $mail->hasTo($driver->email));
});

test('a van driver reminder for a date with no driver is a no-op', function () {
    Mail::fake();

    $termDate = make_notification_term_date();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-van-driver-reminder', $termDate))
        ->assertRedirect()
        ->assertSessionHas('warning');

    Mail::assertNothingSent();
    expect(EmailLog::count())->toBe(0);
});

test('a setup reminder also goes to the members of the setup group', function () {
    Mail::fake();

    $setupGroup = SetupGroup::factory()->create();
    $member = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $driver = make_user(UserRole::Member, ['setup_groups' => []]);
    $setupGroup->van_drivers()->attach($driver->id);

    $termDate = make_notification_term_date(['setup_group_id' => $setupGroup->id]);

    $this->actingAs(make_user(UserRole::Admin, ['setup_groups' => []]))
        ->post(route('term-dates.send-setup-reminder', $termDate))
        ->assertRedirect();

    Mail::assertSent(SetupReminderMail::class, fn ($mail) => $mail->hasTo($member->email));
    Mail::assertSent(SetupReminderMail::class, fn ($mail) => $mail->hasTo($driver->email));

    expect(EmailLog::first()->recipients)->toHaveCount(2);
});

test('changing the setup group of an upcoming date alerts the old and new groups', function () {
    Mail::fake();

    $oldGroup = SetupGroup::factory()->create();
    $newGroup = SetupGroup::factory()->create();
    $oldMember = make_user(UserRole::Member, ['setup_groups' => [$oldGroup->id]]);
    $newMember = make_user(UserRole::Member, ['setup_groups' => [$newGroup->id]]);

    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => $oldGroup->id,
    ]);

    $termDate->update(['setup_group_id' => $newGroup->id]);

    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($oldMember->email));
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($newMember->email));

    $log = EmailLog::where('term_date_id', $termDate->id)->first();
    expect($log)->not->toBeNull();
    expect($log->mailable_class)->toBe(RosterChangedMail::class);
    expect($log->recipients)->toHaveCount(2);
});

test('changing the van driver of an upcoming date alerts the old and new drivers', function () {
    Mail::fake();

    $oldDriver = make_user(UserRole::Member);
    $newDriver = make_user(UserRole::Member);

    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'van_driver_id' => $oldDriver->id,
    ]);

    $termDate->update(['van_driver_id' => $newDriver->id]);

    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($oldDriver->email));
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($newDriver->email));
});

test('changing only the van driver emails only the old and new drivers, not the setup group', function () {
    Mail::fake();

    $group = SetupGroup::factory()->create();
    $groupMember = make_user(UserRole::Member, ['setup_groups' => [$group->id]]);
    $oldDriver = make_user(UserRole::Member);
    $newDriver = make_user(UserRole::Member);

    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => $group->id,
        'van_driver_id' => $oldDriver->id,
    ]);

    $termDate->update(['van_driver_id' => $newDriver->id]);

    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($oldDriver->email));
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($newDriver->email));
    Mail::assertNotSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($groupMember->email));
    expect(EmailLog::where('term_date_id', $termDate->id)->first()->recipients)->toHaveCount(2);
});

test('a setup group change that moves the inferred van driver emails the old and new groups\' drivers', function () {
    Mail::fake();

    $oldGroupDriver = make_user(UserRole::Member);
    $newGroupDriver = make_user(UserRole::Member);
    $oldGroup = SetupGroup::factory()->create();
    $newGroup = SetupGroup::factory()->create();
    $oldGroup->van_drivers()->attach($oldGroupDriver->id);
    $newGroup->van_drivers()->attach($newGroupDriver->id);

    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => $oldGroup->id,
    ]);

    expect($termDate->inferred_van_driver->id)->toBe($oldGroupDriver->id);

    $termDate->update(['setup_group_id' => $newGroup->id]);

    expect($termDate->fresh()->inferred_van_driver->id)->toBe($newGroupDriver->id);
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($oldGroupDriver->email));
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($newGroupDriver->email));
});

test('with van drivers off, a driver change sends nothing and group changes skip the groups\' drivers', function () {
    config(['app.readererer_van_drivers' => false]);
    Mail::fake();

    $groupDriver = make_user(UserRole::Member);
    $oldDriver = make_user(UserRole::Member);
    $newDriver = make_user(UserRole::Member);
    $oldGroup = SetupGroup::factory()->create();
    $newGroup = SetupGroup::factory()->create();
    $oldGroup->van_drivers()->attach($groupDriver->id);
    $member = make_user(UserRole::Member, ['setup_groups' => [$oldGroup->id]]);

    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => $oldGroup->id,
        'van_driver_id' => $oldDriver->id,
    ]);

    $termDate->update(['van_driver_id' => $newDriver->id]);

    Mail::assertNotSent(RosterChangedMail::class);

    $termDate->update(['setup_group_id' => $newGroup->id]);

    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($member->email));
    Mail::assertNotSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($groupDriver->email));
});

test('changing the roster of a past date does not send alerts', function () {
    Mail::fake();

    $driver = make_user(UserRole::Member);
    $termDate = make_notification_term_date(); // The default date is six months ago.

    $termDate->update(['van_driver_id' => $driver->id]);

    Mail::assertNothingSent();
    expect(EmailLog::count())->toBe(0);
});

test('updating a date without touching the roster does not send alerts', function () {
    Mail::fake();

    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
    ]);

    $termDate->update(['end_datetime' => now()->addWeek()->addHours(3)]);

    Mail::assertNothingSent();
});

test('editing a term through the form sends roster change alerts', function () {
    Mail::fake();

    $setupGroup = SetupGroup::factory()->create();
    $member = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);

    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
    ]);
    $term = $termDate->term;

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('terms.update', $term), [
            'name' => $term->name,
            'slug' => $term->slug,
            'term_dates' => [
                [
                    'id' => $termDate->id,
                    'start_datetime' => $termDate->start_datetime->format('Y-m-d H:i:s'),
                    'end_datetime' => $termDate->end_datetime->format('Y-m-d H:i:s'),
                    'setup_group_id' => $setupGroup->id,
                ],
            ],
        ])
        ->assertRedirect();

    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($member->email));
});

test('a moderator can view the notifications overview', function () {
    $termDate = make_notification_term_date();
    $log = EmailLog::create([
        'term_date_id' => $termDate->id,
        'mailable_class' => VanDriverReminderMail::class,
        'subject' => 'Van driver reminder — a rehearsal',
        'status' => EmailStatus::Sent,
    ]);
    $log->recipients()->create(['name' => 'Jane', 'email' => 'jane@example.com', 'status' => EmailStatus::Sent]);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('notifications.index'))
        ->assertOk()
        ->assertSee('Van driver reminder — a rehearsal')
        ->assertSee('Van-driver reminder')
        ->assertSee('Jane');
});

test('ordinary members cannot view the notifications overview', function () {
    $this->actingAs(make_user(UserRole::Member))
        ->get(route('notifications.index'))
        ->assertForbidden();
});

test('guests are redirected to login from the notifications overview', function () {
    $this->get(route('notifications.index'))
        ->assertRedirectContains('/login?redirect=');
});

test('the van driver reminder email renders', function () {
    $driver = make_user(UserRole::Member);
    $termDate = make_notification_term_date(['van_driver_id' => $driver->id]);

    $html = (new VanDriverReminderMail($termDate, $driver))->render();

    expect($html)->toContain('Van driver reminder');
    expect($html)->toContain($driver->first_name);
});

test('changing several dates at once sends each person one email listing only their dates', function () {
    Mail::fake();

    [$old, $new] = SetupGroup::factory()->count(2)->create()->all();
    $oldMember = make_user(UserRole::Member, ['setup_groups' => [$old->id]]);
    $newMember = make_user(UserRole::Member, ['setup_groups' => [$new->id]]);
    $driver = make_user(UserRole::Member, ['setup_groups' => []]);
    $term = Term::factory()->create(['name' => 'Several dates']);
    $dates = collect(range(1, 3))->map(fn (int $week) => make_notification_term_date([
        'term_id' => $term->id,
        'setup_group_id' => $old->id,
        'start_datetime' => now()->addWeeks($week),
        'end_datetime' => now()->addWeeks($week)->addHours(2),
    ]));

    $this->actingAs(make_user(UserRole::Admin, ['setup_groups' => []]))
        ->patch(route('terms.update', $term), [
            'name' => $term->name,
            'slug' => $term->slug,
            'term_dates' => $dates->map(fn (TermDate $date, int $index) => [
                'id' => $date->id,
                'start_datetime' => $date->start_datetime->format('Y-m-d H:i:s'),
                'end_datetime' => $date->end_datetime->format('Y-m-d H:i:s'),
                'setup_group_id' => $index < 2 ? $new->id : $old->id,
                'van_driver_id' => $index === 0 ? null : $driver->id,
            ])->all(),
        ])
        ->assertRedirect();

    $listed = fn ($mail) => $mail->dates->pluck('termDate.id')->all();
    $all = $dates->pluck('id')->all();

    Mail::assertSentTimes(RosterChangedMail::class, 3);
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($oldMember->email) && $listed($mail) === array_slice($all, 0, 2));
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($newMember->email) && $listed($mail) === array_slice($all, 0, 2));
    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($driver->email) && $listed($mail) === array_slice($all, 1));

    expect(EmailLog::where('mailable_class', RosterChangedMail::class)->sole())
        ->term_date_id->toBeNull()
        ->subject->toBe('Setup group / van driver changed for 3 dates')
        ->recipients->toHaveCount(3);
});

test('the roster changed email lists every date', function () {
    $dates = collect([1, 2])->map(fn (int $week) => [
        'termDate' => make_notification_term_date(['start_datetime' => now()->addWeeks($week), 'end_datetime' => now()->addWeeks($week)->addHours(2)]),
        'changes' => ["Change $week."],
    ]);

    $html = (new RosterChangedMail($dates))->render();

    expect($html)->toContain($dates[0]['termDate']->full_name, $dates[1]['termDate']->full_name, 'Change 1.', 'Change 2.', 'the following dates')
        ->and((new RosterChangedMail($dates->take(1)))->render())->toContain('the following date have changed')->not->toContain('Change 2.');
});

test('the roster changed email renders', function () {
    $termDate = make_notification_term_date();

    $html = (new RosterChangedMail(collect([['termDate' => $termDate, 'changes' => ['The setup group is now Group B (was Group A).']]])))->render();

    expect($html)->toContain('changed');
    expect($html)->toContain('Group B');
});

test('a term edit that fails part way saves nothing and sends no alerts', function () {
    Mail::fake();

    $setupGroup = SetupGroup::factory()->create();
    make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $kept = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
    ]);
    $term = $kept->term;
    $removed = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->addWeeks(2),
        'end_datetime' => now()->addWeeks(2)->addHours(2),
    ]);
    TermDate::creating(fn () => throw new RuntimeException('Database went away'));

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => 'Renamed',
        'slug' => $term->slug,
        'term_dates' => [
            [
                'id' => $kept->id,
                'start_datetime' => $kept->start_datetime->format('Y-m-d H:i:s'),
                'end_datetime' => $kept->end_datetime->format('Y-m-d H:i:s'),
                'setup_group_id' => $setupGroup->id,
            ],
            [
                'start_datetime' => now()->addWeeks(3)->format('Y-m-d H:i:s'),
                'end_datetime' => now()->addWeeks(3)->addHours(2)->format('Y-m-d H:i:s'),
            ],
        ],
    ]))->toThrow(RuntimeException::class);

    expect($term->fresh()->name)->not->toBe('Renamed');
    expect($kept->fresh()->setup_group_id)->toBeNull();
    expect($removed->fresh()->trashed())->toBeFalse();
    Mail::assertNothingSent();
    expect(EmailLog::count())->toBe(0);
});

test('a roster change alert names the previous setup group', function () {
    Mail::fake();

    $oldGroup = SetupGroup::factory()->create(['name' => 'Old group']);
    $newGroup = SetupGroup::factory()->create(['name' => 'New group']);
    make_user(UserRole::Member, ['setup_groups' => [$oldGroup->id]]);
    $termDate = make_notification_term_date([
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => $oldGroup->id,
    ]);

    $termDate->update(['setup_group_id' => $newGroup->id]);

    Mail::assertSent(RosterChangedMail::class, fn ($mail) => in_array('The setup group is now New group (was Old group).', $mail->dates->sole()['changes'], true));
});

test('with email logging on, emails are written to the email log file instead of sent', function () {
    Mail::fake();
    config(['app.readererer_log_emails' => true]);
    $path = storage_path('logs/emails-'.now()->format('Y-m-d').'.log');
    @unlink($path);

    $driver = make_user(UserRole::Member);
    $termDate = make_notification_term_date(['van_driver_id' => $driver->id]);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-van-driver-reminder', $termDate))
        ->assertRedirect();

    Mail::assertNothingSent();
    expect(file_get_contents($path))
        ->toContain('To: '.$driver->name.' <'.$driver->email.'>')
        ->toContain(VanDriverReminderMail::class);
    expect(EmailLog::where('term_date_id', $termDate->id)->first()->status)->toBe(EmailStatus::Sent);

    @unlink($path);
});

test('the date concerned links to the term date overview', function () {
    $termDate = make_notification_term_date();
    EmailLog::create([
        'term_date_id' => $termDate->id,
        'mailable_class' => VanDriverReminderMail::class,
        'subject' => 'Van driver reminder',
        'status' => EmailStatus::Sent,
    ]);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('notifications.index'))
        ->assertSee(route('term-dates.show', $termDate), false);
});

test('the send button previews the email in a modal only while the setting is on', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_notification_term_date([], $ensemble);
    $admin = make_user(UserRole::Admin);
    $subject = e(__('Attendance list — :ensemble — :name', ['ensemble' => $ensemble->name, 'name' => $termDate->full_name]));

    $this->actingAs($admin)->get(route('term-dates.show', $termDate))
        ->assertOk()
        ->assertDontSee('modal-preview-attendance-list-mail');

    config(['app.readererer_email_previews' => true]);

    $this->actingAs($admin)->get(route('term-dates.show', $termDate))
        ->assertOk()
        ->assertSee('data-bs-target="#modal-preview-attendance-list-mail-'.$termDate->id.'"', false)
        ->assertSee('<h4 class="modal-title" id="modal-preview-attendance-list-mail-'.$termDate->id.'-title">'.$subject.'</h4>', false)
        ->assertSee('<iframe sandbox data-email-preview="'.e(route('term-dates.email-preview', ['termDate' => $termDate, 'mailable' => 'attendance-list', 'ensemble' => $ensemble->id])).'"', false)
        ->assertDontSee('&lt;!DOCTYPE', false);
});

test('the email preview renders the email a send button would send', function () {
    config(['app.readererer_email_previews' => true]);
    $ensemble = Ensemble::factory()->create();
    $termDate = make_notification_term_date([], $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('term-dates.email-preview', ['termDate' => $termDate, 'mailable' => 'attendance-list', 'ensemble' => $ensemble->id]))
        ->assertOk()
        ->assertSee('<!DOCTYPE', false)
        ->assertSee(e($ensemble->name), false);
});

test('the email preview is refused without the setting, the right to send, or an ensemble the date emails', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_notification_term_date([], $ensemble);
    $url = route('term-dates.email-preview', ['termDate' => $termDate, 'mailable' => 'attendance-list', 'ensemble' => $ensemble->id]);

    $this->actingAs(make_user(UserRole::Admin))->get($url)->assertNotFound();

    config(['app.readererer_email_previews' => true]);

    $this->actingAs(make_user(UserRole::Member))->get($url)->assertForbidden();
    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('term-dates.email-preview', ['termDate' => $termDate, 'mailable' => 'attendance-list', 'ensemble' => 0]))
        ->assertNotFound();
});

test('each date on the upcoming rehearsals page previews and sends its own email', function () {
    config(['app.readererer_email_previews' => true]);
    $ensemble = Ensemble::factory()->create();
    $dates = collect([1, 2])->map(fn (int $weeks) => make_notification_term_date(['start_datetime' => now()->addWeeks($weeks), 'end_datetime' => now()->addWeeks($weeks)->addHours(2)], $ensemble));

    $this->actingAs(make_user(UserRole::Admin))->get(route('attendance.register.index'))
        ->assertOk()
        ->assertSeeInOrder($dates->flatMap(fn (TermDate $termDate) => [
            'action="'.route('term-dates.send-attendance-list', $termDate).'"',
            'data-bs-target="#modal-preview-attendance-list-mail-'.$termDate->id.'"',
            'id="modal-preview-attendance-list-mail-'.$termDate->id.'"',
            e($termDate->full_name),
        ])->all(), false);
});

function make_rota_date(SetupGroup $group, int $weeksAhead, array $attributes = []): TermDate
{
    return make_notification_term_date(array_merge([
        'start_datetime' => now()->addWeeks($weeksAhead),
        'end_datetime' => now()->addWeeks($weeksAhead)->addHours(2),
        'setup_group_id' => $group->id,
    ], $attributes));
}

test('changing a setup group\'s van drivers sends each affected driver one email with their next three dates', function () {
    Mail::fake();

    $group = SetupGroup::factory()->create();
    $oldDriver = make_user(UserRole::Member);
    $newDriver = make_user(UserRole::Member);
    $group->van_drivers()->attach($oldDriver->id);
    $dates = collect([1, 2, 3, 4])->map(fn (int $weeks) => make_rota_date($group, $weeks));

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('setupgroups.update', $group), ['name' => $group->name, 'week' => $group->week, 'color' => $group->color->value, 'van_drivers' => [$newDriver->id]])
        ->assertSessionHasNoErrors();

    Mail::assertSent(VanDriverDatesChangedMail::class, 2);
    Mail::assertSent(VanDriverDatesChangedMail::class, fn ($mail) => $mail->hasTo($newDriver->email)
        && $mail->termDates->pluck('id')->all() === $dates->take(3)->pluck('id')->all());
    Mail::assertSent(VanDriverDatesChangedMail::class, fn ($mail) => $mail->hasTo($oldDriver->email) && $mail->termDates->isEmpty());

    expect(EmailLog::where('mailable_class', VanDriverDatesChangedMail::class)->count())->toBe(1);
});

test('saving a setup group without changing who drives sends no rota email', function () {
    Mail::fake();

    $group = SetupGroup::factory()->create();
    $driver = make_user(UserRole::Member);
    $group->van_drivers()->attach($driver->id);
    make_rota_date($group, 1);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('setupgroups.update', $group), ['name' => 'Renamed', 'week' => $group->week, 'color' => $group->color->value, 'van_drivers' => [$driver->id]])
        ->assertSessionHasNoErrors();

    Mail::assertNothingSent();
});

test('a date with an assigned driver is left out of rota emails', function () {
    Mail::fake();

    $group = SetupGroup::factory()->create();
    $newDriver = make_user(UserRole::Member);
    make_rota_date($group, 1, ['van_driver_id' => make_user(UserRole::Member)->id]);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('setupgroups.update', $group), ['name' => $group->name, 'week' => $group->week, 'color' => $group->color->value, 'van_drivers' => [$newDriver->id]])
        ->assertSessionHasNoErrors();

    Mail::assertNothingSent();
});

test('changing the setup group of a date does not alert its assigned driver', function () {
    Mail::fake();

    $driver = make_user(UserRole::Member);
    $newGroup = SetupGroup::factory()->create();
    $member = make_user(UserRole::Member, ['setup_groups' => [$newGroup->id]]);
    $termDate = make_rota_date(SetupGroup::factory()->create(), 1, ['van_driver_id' => $driver->id]);

    $termDate->update(['setup_group_id' => $newGroup->id]);

    Mail::assertSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($member->email));
    Mail::assertNotSent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($driver->email));
});

test('the van driver dates changed email renders', function () {
    $termDate = make_notification_term_date();

    expect((new VanDriverDatesChangedMail(make_user(), collect([$termDate])))->render())->toContain($termDate->name);
    expect((new VanDriverDatesChangedMail(make_user(), collect()))->render())->toContain('no upcoming dates');
});
