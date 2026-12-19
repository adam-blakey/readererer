<?php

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
use App\Services\VanDriverRota;
use Illuminate\Support\Facades\Mail;

function hidden_term_setup(): array
{
    $ensemble = Ensemble::factory()->create();
    $term = Term::factory()->create(['name' => 'Draft season', 'slug' => 'draft-season', 'hidden' => true]);
    TermDate::forceCreate(['term_id' => $term->id, 'start_datetime' => now()->addWeek(), 'end_datetime' => now()->addWeek()->addHours(2)]);
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    return [$ensemble, $term, $member];
}

test('members cannot see or reply to the poll of a hidden term', function () {
    [$ensemble, $term, $member] = hidden_term_setup();
    $poll = ['ensemble' => $ensemble->slug, 'term' => $term->slug];

    $this->actingAs($member)->get(route('ensembles.show', $ensemble))->assertDontSee('Draft season');
    $this->get(route('attendance.poll.show', $poll))->assertNotFound();
    $this->post(route('attendance.poll.store', $poll))->assertNotFound();
    $this->get(route('attendance.poll.history', $poll + ['user' => $member]))->assertNotFound();
});

test('moderators can open the poll of a hidden term', function () {
    [$ensemble, $term] = hidden_term_setup();

    $this->actingAs(make_user(UserRole::Moderator))->get(route('attendance.poll.show', ['ensemble' => $ensemble->slug, 'term' => $term->slug]))->assertOk();
});

test('an admin can hide and unhide a term', function () {
    $term = Term::factory()->create();
    $this->actingAs(make_user(UserRole::Admin));

    $this->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'hidden' => '1'])->assertSessionHasNoErrors();
    expect($term->fresh()->hidden)->toBeTrue();

    $this->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'hidden' => '0']);
    expect($term->fresh()->hidden)->toBeFalse();
});

test('the dashboard and date pages leave out the dates of a hidden term for members', function () {
    [$ensemble, $term, $member] = hidden_term_setup();
    $rehearsal = $term->term_dates()->sole();
    $concert = make_term_date($term, $ensemble);

    $this->actingAs($member)->get(route('dashboard'))
        ->assertOk()
        ->assertViewHas('nextRehearsal', null)
        ->assertViewHas('nextConcerts', fn ($concerts) => $concerts->isEmpty());
    $this->get(route('term-dates.show', $rehearsal))->assertNotFound();
    $this->get(route('ensembles.seating-plan.download', ['ensemble' => $ensemble, 'termDate' => $concert]))->assertNotFound();
});

function hidden_term_roster(bool $hidden): array
{
    config(['app.readererer_setup_groups' => true, 'app.readererer_van_drivers' => true, 'app.readererer_reminder_minutes' => 24 * 60]);

    $setupGroup = SetupGroup::factory()->create();
    $driver = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $setupGroup->van_drivers()->attach($driver->id, ['sort' => 0]);
    $term = Term::factory()->create(['hidden' => $hidden]);
    $termDate = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->addHours(12),
        'end_datetime' => now()->addHours(14),
        'setup_group_id' => $setupGroup->id,
    ]);

    return [$setupGroup, $driver, $termDate];
}

test('the dashboard shows the next setup and van drive of a hidden term to moderators only', function () {
    [$setupGroup, $driver, $termDate] = hidden_term_roster(true);
    $moderator = make_user(UserRole::Moderator, ['setup_groups' => [$setupGroup->id]]);
    $assigned = TermDate::forceCreate([
        'term_id' => $termDate->term_id,
        'start_datetime' => now()->addDays(2),
        'end_datetime' => now()->addDays(2)->addHours(2),
        'setup_group_id' => $setupGroup->id,
        'van_driver_id' => $moderator->id,
    ]);
    join_ensemble($driver, Ensemble::factory()->create());
    join_ensemble($moderator, Ensemble::factory()->create());

    $this->actingAs($driver)->get(route('dashboard'))
        ->assertViewHas('nextSetup', fn ($date) => $date === null)
        ->assertViewHas('nextVanDrive', fn ($date) => $date === null);

    $this->actingAs($moderator)->get(route('dashboard'))
        ->assertViewHas('nextSetup', fn ($date) => $date->is($termDate))
        ->assertViewHas('nextVanDrive', fn ($date) => $date->is($assigned));
});

test('the dashboard keeps a rehearsal, setup and van drive until the date ends', function () {
    [, $driver, $termDate] = hidden_term_roster(false);
    $termDate->forceFill(['start_datetime' => now()->subHour(), 'end_datetime' => now()->addHour(), 'van_driver_id' => $driver->id])->save();
    join_ensemble($driver, Ensemble::factory()->create());

    $this->actingAs($driver)->get(route('dashboard'))
        ->assertViewHas('nextRehearsal', fn ($date) => $date->is($termDate))
        ->assertViewHas('nextSetup', fn ($date) => $date->is($termDate))
        ->assertViewHas('nextVanDrive', fn ($date) => $date->is($termDate));
});

test('reminders are not emailed for a hidden term', function () {
    Mail::fake();
    [$setupGroup, $driver, $termDate] = hidden_term_roster(true);
    $termDate->update(['van_driver_id' => $driver->id]);
    $admin = make_user();
    Ensemble::factory()->create()->admins()->attach($admin->id);

    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertNothingSent();
    expect(EmailLog::count())->toBe(0);
});

test('reminders are emailed for the same dates in a shown term', function () {
    Mail::fake();
    [$setupGroup, $driver, $termDate] = hidden_term_roster(false);
    $termDate->update(['van_driver_id' => $driver->id]);
    $admin = make_user();
    Ensemble::factory()->create()->admins()->attach($admin->id);

    $this->artisan('reminders:send')->assertSuccessful();

    Mail::assertSent(AttendanceListMail::class);
    Mail::assertSent(SetupReminderMail::class);
    Mail::assertSent(VanDriverReminderMail::class);
});

test('roster changes to a hidden term are not emailed', function () {
    Mail::fake();
    [$setupGroup, $driver, $termDate] = hidden_term_roster(true);
    $other = SetupGroup::factory()->create();

    $termDate->update(['setup_group_id' => $other->id, 'van_driver_id' => $driver->id]);

    Mail::assertNothingSent();
});

test('roster changes to a shown term are emailed', function () {
    Mail::fake();
    [$setupGroup, $driver, $termDate] = hidden_term_roster(false);

    $termDate->update(['van_driver_id' => $driver->id]);

    Mail::assertSent(RosterChangedMail::class);
});

test('van rota changes to a hidden term are not emailed', function () {
    Mail::fake();
    [$setupGroup] = hidden_term_roster(true);
    $newDriver = make_user();

    app(VanDriverRota::class)->notifyingChanges(fn () => $setupGroup->van_drivers()->sync([$newDriver->id => ['sort' => 0]]));

    Mail::assertNothingSent();
});

test('van rota changes to a shown term are emailed', function () {
    Mail::fake();
    [$setupGroup] = hidden_term_roster(false);
    $newDriver = make_user();

    app(VanDriverRota::class)->notifyingChanges(fn () => $setupGroup->van_drivers()->sync([$newDriver->id => ['sort' => 0]]));

    Mail::assertSent(VanDriverDatesChangedMail::class);
});
