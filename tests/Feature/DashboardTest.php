<?php

use App\Enums\AttendanceStatus;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Features\DashboardNotices;
use App\Features\DashboardPolls;
use App\Features\RegisterPrompt;
use App\Mail\AttendanceListMail;
use App\Models\Attendance;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use Laravel\Pennant\Feature;

test('the dashboard shows the part and seat for each ensemble', function () {
    $member = make_user(UserRole::Member);
    join_ensemble($member, Ensemble::factory()->create(), InstrumentFamily::factory()->create(['name' => 'Oboes']), 'B', 3);
    join_ensemble_without_instrument($member, Ensemble::factory()->create());

    $this->actingAs($member)->get('/dashboard')
        ->assertOk()
        ->assertSee('Oboes')
        ->assertSee('Row B, seat 3')
        ->assertSee('No part');
});

test('members see the dashboard with their ensembles and upcoming dates', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $term = Term::factory()->create();
    $rehearsal = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
    ]);
    $concert = tap(TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->addMonth(),
        'end_datetime' => now()->addMonth()->addHours(3),
    ]), fn (TermDate $termDate) => $termDate->concert_ensembles()->attach($ensemble));

    $response = $this->actingAs($member)->get('/dashboard');

    $response->assertOk();
    $response->assertViewIs('dashboard.index');
    expect($response->viewData('ensembles')->pluck('id')->all())->toBe([$ensemble->id]);
    expect($response->viewData('nextRehearsal')->id)->toBe($rehearsal->id);
    expect($response->viewData('nextConcerts')->pluck('id')->all())->toBe([$concert->id]);
});

test('the dashboard renders upcoming dates in words rather than raw datetimes', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $term = Term::factory()->create();
    $start = now()->addDays(5)->setTime(19, 0);
    $rehearsal = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => $start,
        'end_datetime' => $start->copy()->setTime(21, 30),
    ]);

    $response = $this->actingAs($member)->get('/dashboard');

    $response->assertOk();
    $response->assertSee($rehearsal->schedule_label);
    $response->assertSee('In 5 days');
    $response->assertDontSee($start->format('Y-m-d H:i:s'));
});

test('concerts for other ensembles are not shown as the member\'s next concerts', function () {
    $ensemble = Ensemble::factory()->create();
    $otherEnsemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $term = Term::factory()->create();
    tap(TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->addMonth(),
        'end_datetime' => now()->addMonth()->addHours(3),
    ]), fn (TermDate $termDate) => $termDate->concert_ensembles()->attach($otherEnsemble));

    $response = $this->actingAs($member)->get('/dashboard');

    expect($response->viewData('nextConcerts'))->toHaveCount(0);
});

test('past term dates are not offered as the next rehearsal', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $term = Term::factory()->create();
    TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->subWeek(),
        'end_datetime' => now()->subWeek()->addHours(2),
    ]);

    $response = $this->actingAs($member)->get('/dashboard');

    expect($response->viewData('nextRehearsal'))->toBeNull();
});

test('ensemble logins are shown their ensemble page instead of the dashboard', function () {
    $ensemble = Ensemble::factory()->create();
    $ensembleLogin = make_user(UserRole::Ensemble);
    join_ensemble($ensembleLogin, $ensemble);

    $response = $this->actingAs($ensembleLogin)->get('/dashboard');

    $response->assertOk();
    $response->assertViewIs('ensembles.show');
    expect($response->viewData('ensemble')->id)->toBe($ensemble->id);
});

test('the dashboard shows the user\'s next van drive from the setup group rotation', function () {
    $setupGroup = SetupGroup::factory()->create();
    $driver = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    join_ensemble($driver, Ensemble::factory()->create());
    $setupGroup->van_drivers()->attach($driver->id, ['sort' => 0]);

    $term = Term::factory()->create();
    $termDate = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => $setupGroup->id,
    ]);

    $response = $this->actingAs($driver)->get('/dashboard');

    $response->assertOk();
    expect($response->viewData('nextVanDrive')->id)->toBe($termDate->id);
    expect($response->viewData('nextSetup')->id)->toBe($termDate->id);
    $response->assertSee("Next time you're driving the van");
    $response->assertSee('Next time your group is setting up');
});

test('a van drive the user was assigned outside their setup group is shown', function () {
    $member = make_user(UserRole::Member);
    join_ensemble($member, Ensemble::factory()->create());

    $termDate = TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => SetupGroup::factory()->create()->id,
        'van_driver_id' => $member->id,
    ]);

    $response = $this->actingAs($member)->get('/dashboard');

    expect($response->viewData('nextVanDrive')->id)->toBe($termDate->id);
    $response->assertSee("Next time you're driving the van");
});

test('a member of some setup groups who drives the van for another sees each duty from the right groups', function () {
    [$first, $second, $driven] = SetupGroup::factory(3)->create();
    $member = make_user(UserRole::Member, ['setup_groups' => [$first->id, $second->id]]);
    join_ensemble($member, Ensemble::factory()->create());
    $driven->van_drivers()->attach($member->id, ['sort' => 0]);
    $date = fn (SetupGroup $group, int $days) => TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => now()->addDays($days),
        'end_datetime' => now()->addDays($days)->addHours(2),
        'setup_group_id' => $group->id,
    ]);
    $drive = $date($driven, 3);
    $setup = $date($second, 5);
    $date($first, 7);

    $response = $this->actingAs($member)->get('/dashboard');

    $response->assertOk()->assertSee('Your setup groups')->assertSee($first->name)->assertSee($second->name);
    expect($response->viewData('nextSetup')->id)->toBe($setup->id)
        ->and($response->viewData('nextVanDrive')->id)->toBe($drive->id)
        ->and($response->viewData('drivesTheVan'))->toBeTrue();
});

test('members who never drive the van are not shown a van driving section', function () {
    $setupGroup = SetupGroup::factory()->create();
    $member = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    join_ensemble($member, Ensemble::factory()->create());

    $response = $this->actingAs($member)->get('/dashboard');

    $response->assertOk();
    expect($response->viewData('drivesTheVan'))->toBeFalse();
    $response->assertDontSee("Next time you're driving the van");
    $response->assertSee('Next time your group is setting up');
});

test('a member in no ensemble sees an empty state instead of rehearsals, setup and van driving', function () {
    $setupGroup = SetupGroup::factory()->create();
    $member = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $setupGroup->van_drivers()->attach($member->id, ['sort' => 0]);

    TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
        'setup_group_id' => $setupGroup->id,
    ]);

    $response = $this->actingAs($member)->get('/dashboard');

    $response->assertOk();
    $response->assertSee('You are not currently a member of any ensembles.');
    $response->assertDontSee('Upcoming rehearsals and concerts');
    $response->assertDontSee('Your setup group');
    $response->assertDontSee("Next time you're driving the van");
    $response->assertViewMissing('nextRehearsal');
});

test('the empty dashboard only mentions setup groups while that feature is on', function () {
    $member = make_user(UserRole::Member);

    config(['app.readererer_setup_groups' => true]);
    $this->actingAs($member)->get('/dashboard')
        ->assertSee('Your rehearsals, concerts, and setup groups will appear here once you&#039;ve been added to an ensemble.', false);

    config(['app.readererer_setup_groups' => false]);
    $this->actingAs($member)->get('/dashboard')
        ->assertSee('Your rehearsals and concerts will appear here once you&#039;ve been added to an ensemble.', false)
        ->assertDontSee('setup groups will appear');
});

test('an ensemble login that is not linked to an ensemble is refused rather than erroring', function () {
    $this->actingAs(make_user(UserRole::Ensemble))->get('/dashboard')->assertForbidden();
});

test('moderators and admins see recent attendance updates and notifications on the dashboard', function (UserRole $role) {
    $response = $this->actingAs(make_user($role))->get('/dashboard')->assertOk();

    $response->assertSee('Attendance updates')
        ->assertSee('href="'.route('attendance.index').'"', false)
        ->assertSee('href="'.route('notifications.index').'"', false);
})->with([UserRole::Moderator, UserRole::Admin]);

test('members do not see attendance updates or notifications on the dashboard', function () {
    $response = $this->actingAs(make_user(UserRole::Member))->get('/dashboard')->assertOk();

    $response->assertDontSee('Attendance updates')
        ->assertDontSee('href="'.route('notifications.index').'"', false);
    expect($response->viewData('attendanceUpdates'))->toBeNull()
        ->and($response->viewData('notifications'))->toBeNull();
});

function dashboard_sort_fixtures(): User
{
    $admin = make_user(UserRole::Admin);
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date();

    foreach (['Alpha' => 1, 'Bravo' => 2] as $name => $daysAgo) {
        $member = make_user(UserRole::Member, ['first_name' => 'Member', 'last_name' => $name]);
        Attendance::create(['user_id' => $member->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => AttendanceStatus::Attending, 'edit_user_id' => $admin->id, 'edit_ip' => '127.0.0.1'])
            ->forceFill(['created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo)])->saveQuietly();
        EmailLog::create(['term_date_id' => $termDate->id, 'mailable_class' => AttendanceListMail::class, 'subject' => "Subject {$name}", 'status' => EmailStatus::Sent])
            ->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();
    }

    return $admin;
}

test('the dashboard tables sort by their own query parameters without disturbing each other', function () {
    $admin = dashboard_sort_fixtures();

    $this->actingAs($admin)->get('/dashboard')
        ->assertSeeInOrder(['Member Alpha', 'Member Bravo'])
        ->assertSeeInOrder(['Subject Alpha', 'Subject Bravo']);

    $this->actingAs($admin)->get('/dashboard?orderby=updated_at&order=asc')
        ->assertSeeInOrder(['Member Bravo', 'Member Alpha'])
        ->assertSeeInOrder(['Subject Alpha', 'Subject Bravo']);

    $this->actingAs($admin)->get('/dashboard?orderby=created_at&order=asc')
        ->assertSeeInOrder(['Member Alpha', 'Member Bravo'])
        ->assertSeeInOrder(['Subject Bravo', 'Subject Alpha']);

    $this->actingAs($admin)->get('/dashboard?orderby=subject&order=desc')
        ->assertSeeInOrder(['Member Alpha', 'Member Bravo'])
        ->assertSeeInOrder(['Subject Bravo', 'Subject Alpha']);
});

function register_prompt_date(string $start, string $end, bool $concertFor = false, ?Ensemble $ensemble = null): TermDate
{
    $termDate = TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => now()->modify($start),
        'end_datetime' => now()->modify($end),
    ]);

    if ($ensemble) {
        $termDate->concert_ensembles()->attach($ensemble);
    }

    return $termDate;
}

function turn_on_register_prompt(): void
{
    config(['app.readererer_feature_flags' => [RegisterPrompt::class => ['enabled' => true]]]);
    Feature::flushCache();
}

test('moderators are asked to take the register from reminder time until an hour after the end, for clashing dates too', function () {
    turn_on_register_prompt();
    config(['app.readererer_reminder_minutes' => 120]);
    $ensemble = Ensemble::factory()->create();
    $other = Ensemble::factory()->create();

    $soon = register_prompt_date('+90 minutes', '+3 hours');
    $concert = register_prompt_date('-2 hours', '-30 minutes', ensemble: $ensemble);
    $tooEarly = register_prompt_date('+3 hours', '+5 hours');
    $over = register_prompt_date('-4 hours', '-2 hours');

    $due = $this->actingAs(make_user(UserRole::Moderator))->get('/dashboard')->assertOk()
        ->assertSee(route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $concert]))
        ->assertDontSee(route('attendance.register.show', ['ensemble' => $other, 'termDate' => $concert]))
        ->assertSee(route('attendance.register.show', ['ensemble' => $other, 'termDate' => $soon]))
        ->viewData('registersDue');

    expect($due->pluck('term_date.id')->all())->toBe([$concert->id, $soon->id]);
});

test('with reminders off the register prompt starts when the date starts', function () {
    turn_on_register_prompt();
    config(['app.readererer_reminder_minutes' => 0]);
    Ensemble::factory()->create();
    $started = register_prompt_date('-10 minutes', '+2 hours');
    register_prompt_date('+10 minutes', '+2 hours');

    $due = $this->actingAs(make_user(UserRole::Admin))->get('/dashboard')->viewData('registersDue');

    expect($due->pluck('term_date.id')->all())->toBe([$started->id]);
});

test('the register prompt follows the settings for its time before and after a date', function () {
    turn_on_register_prompt();
    config(['app.readererer_reminder_minutes' => 120, 'app.readererer_register_prompt_before_minutes' => 30, 'app.readererer_register_prompt_after_minutes' => 180]);
    Ensemble::factory()->create();
    $soon = register_prompt_date('+20 minutes', '+2 hours');
    register_prompt_date('+90 minutes', '+3 hours');
    $endedEarlier = register_prompt_date('-4 hours', '-150 minutes');
    register_prompt_date('-5 hours', '-4 hours');

    $due = $this->actingAs(make_user(UserRole::Admin))->get('/dashboard')->viewData('registersDue');

    expect($due->pluck('term_date.id')->all())->toBe([$endedEarlier->id, $soon->id]);
});

test('members and sites without the flag see no register prompt', function (UserRole $role, bool $flag) {
    if ($flag) {
        turn_on_register_prompt();
    }
    $ensemble = Ensemble::factory()->create();
    $user = make_user($role);
    join_ensemble($user, $ensemble);
    register_prompt_date('-10 minutes', '+2 hours');

    expect($this->actingAs($user)->get('/dashboard')->viewData('registersDue'))->toBeEmpty();
})->with([
    'member with the flag' => [UserRole::Member, true],
    'moderator without the flag' => [UserRole::Moderator, false],
]);

test('dismissing a dashboard notice moves it to the dismissed notices section', function () {
    config(['app.readererer_feature_flags' => [DashboardNotices::class => ['enabled' => true]]]);
    Feature::flushCache();
    $member = make_user(UserRole::Member);

    $this->actingAs($member)->get('/dashboard')
        ->assertSee('Install the app')
        ->assertDontSee('Dismissed notices');

    $this->put(route('dashboard.notices.dismiss', 'install-app'))->assertRedirect(route('dashboard'));
    $this->put(route('dashboard.notices.dismiss', 'install-app'));

    expect($member->fresh()->setting('dismissed_notices'))->toBe(['install-app']);
    $response = $this->get('/dashboard')->assertSee('Dismissed notices')->assertSee('Install the app');
    expect($response->viewData('notices'))->toBeEmpty();
    $this->put('/dashboard/notices/unknown/dismiss')->assertNotFound();
});

test('dashboard notices are hidden while their flag is off', function () {
    $this->actingAs(make_user(UserRole::Member))->get('/dashboard')->assertDontSee('Install the app');
    $this->put(route('dashboard.notices.dismiss', 'install-app'))->assertBadRequest();
});

test('the dashboard lists the current polls of the user\'s ensembles', function () {
    config(['app.readererer_feature_flags' => [DashboardPolls::class => ['enabled' => true]]]);
    Feature::flushCache();

    $member = make_user(UserRole::Member);
    $ensemble = Ensemble::factory()->create();
    join_ensemble($member, $ensemble);
    $other = Ensemble::factory()->create();

    $current = Term::factory()->create(['name' => 'Spring term']);
    TermDate::forceCreate(['term_id' => $current->id, 'start_datetime' => now()->addWeek(), 'end_datetime' => now()->addWeek()->addHours(2)]);
    $past = Term::factory()->create(['name' => 'Old term']);
    TermDate::forceCreate(['term_id' => $past->id, 'start_datetime' => now()->subMonth(), 'end_datetime' => now()->subMonth()->addHours(2)]);

    $this->actingAs($member)->get('/dashboard')
        ->assertOk()
        ->assertSeeInOrder(['Your ensembles', 'Your polls', 'Spring term', 'Upcoming rehearsals and concerts'])
        ->assertSee(route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $current]), false)
        ->assertDontSee(route('attendance.poll.show', ['ensemble' => $other, 'term' => $current]), false)
        ->assertDontSee('Old term');
});
