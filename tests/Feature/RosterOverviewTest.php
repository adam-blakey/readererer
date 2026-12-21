<?php

use App\Enums\UserRole;
use App\Features\RosterOverview;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use Laravel\Pennant\Feature;

function roster_date(string $start, array $attributes = []): TermDate
{
    return TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => now()->modify($start),
        'end_datetime' => now()->modify($start)->addHours(2),
        ...$attributes,
    ]);
}

function turn_on_roster_overview(): void
{
    config([
        'app.readererer_setup_groups' => true,
        'app.readererer_van_drivers' => true,
        'app.readererer_feature_flags' => [RosterOverview::class => ['enabled' => true]],
    ]);
    Feature::flushCache();
}

test('with the flag on the upcoming rehearsals page shows each date\'s setup group and van driver', function () {
    turn_on_roster_overview();
    $setupGroup = SetupGroup::factory()->create(['name' => 'Group Alpha']);
    $driver = make_user(UserRole::Member, ['first_name' => 'Vanna', 'last_name' => 'Wheeler']);
    $setupGroup->van_drivers()->attach($driver->id, ['sort' => 0]);
    roster_date('+1 day', ['setup_group_id' => $setupGroup->id]);
    roster_date('+2 days');

    $this->actingAs(make_user(UserRole::Moderator))->get(route('attendance.register.index'))
        ->assertOk()
        ->assertSeeInOrder(['Setup group', 'Van driver'])
        ->assertSeeInOrder(['Vanna Wheeler', 'No van driver!']);
});

test('with the flag off the upcoming rehearsals page has no roster columns', function () {
    config(['app.readererer_setup_groups' => true, 'app.readererer_van_drivers' => true]);
    roster_date('+1 day');

    $this->actingAs(make_user(UserRole::Moderator))->get(route('attendance.register.index'))
        ->assertOk()
        ->assertDontSee('No van driver!');
});

test('admins see the upcoming van drivers in date order on the dashboard', function () {
    turn_on_roster_overview();
    $later = roster_date('+3 days', ['van_driver_id' => make_user(UserRole::Member, ['first_name' => 'Later', 'last_name' => 'Driver'])->id]);
    $sooner = roster_date('+1 day', ['van_driver_id' => make_user(UserRole::Member, ['first_name' => 'Sooner', 'last_name' => 'Driver'])->id]);
    roster_date('-3 days');

    $response = $this->actingAs(make_user(UserRole::Admin))->get('/dashboard')
        ->assertOk()
        ->assertSeeInOrder(['<h2 class="mb-0 card-heading">Upcoming rehearsals</h2>', 'Sooner Driver', 'Later Driver'], false);

    expect($response->viewData('upcomingVanDrivers')->modelKeys())->toBe([$sooner->id, $later->id]);
});

test('moderators do not see the upcoming van drivers', function () {
    turn_on_roster_overview();

    $this->actingAs(make_user(UserRole::Moderator))->get('/dashboard')
        ->assertOk()
        ->assertDontSee('<h2 class="mb-0 card-heading">Upcoming rehearsals</h2>', false);
});
