<?php

use App\Enums\UserRole;
use App\Features\Search;
use App\Models\Ensemble;
use App\Models\Location;
use Laravel\Pennant\Feature;

beforeEach(function () {
    config(['app.readererer_feature_flags' => [Search::class => ['enabled' => true]]]);
    Feature::flushCache();
});

test('an index page filters by every word of its search', function () {
    make_user(UserRole::Member, ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    make_user(UserRole::Member, ['first_name' => 'Ada', 'last_name' => 'Byron']);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('users.index', ['search' => 'ada love']))
        ->assertOk()
        ->assertSee('name="search"', false)
        ->assertSee('Lovelace')
        ->assertDontSee('Byron');
});

test('related columns are searched too', function () {
    $term_date = make_term_date();
    $term_date->term->update(['name' => 'Spring Term']);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('attendance.register.index', ['search' => 'spring']))
        ->assertOk()
        ->assertSee($term_date->date_label);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('attendance.register.index', ['search' => 'autumn']))
        ->assertOk()
        ->assertSee('No results found.');
});

test('global search finds records and pages the user may open, but not archived ones', function () {
    Location::factory()->create(['name' => 'Town Hall']);
    Location::factory()->create(['name' => 'Old Hall'])->delete();

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('search', ['q' => 'hall']))
        ->assertOk()
        ->assertSee('Town Hall')
        ->assertDontSee('Old Hall');

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('search', ['q' => 'backups']))
        ->assertSee(route('settings.edit').'#backups');

    $this->actingAs(make_user(UserRole::Member))
        ->get(route('search', ['q' => 'hall']))
        ->assertOk()
        ->assertDontSee('Town Hall');

    $this->actingAs(make_user(UserRole::Member))
        ->get(route('search', ['q' => 'settings']))
        ->assertDontSee(route('settings.edit'));
});

test('members find only the users and ensembles they may open', function () {
    $mine = Ensemble::factory()->create(['name' => 'Brass One']);
    Ensemble::factory()->create(['name' => 'Brass Two']);
    $member = make_user(UserRole::Member, ['first_name' => 'Zed', 'last_name' => 'Me']);
    make_user(UserRole::Member, ['first_name' => 'Zed', 'last_name' => 'Other']);
    join_ensemble($member, $mine);

    $this->actingAs($member)->get(route('search', ['q' => 'brass']))
        ->assertSee('Brass One')
        ->assertDontSee('Brass Two');

    $this->actingAs($member)->get(route('search', ['q' => 'zed']))
        ->assertSee('<h3 class="card-title">Users</h3>', false)
        ->assertDontSee('Zed Other');
});

test('search is hidden while its flag is off', function () {
    config(['app.readererer_feature_flags' => []]);
    Feature::flushCache();

    $this->actingAs(make_user(UserRole::Moderator))->get(route('users.index'))->assertDontSee('name="search"', false);
    $this->actingAs(make_user(UserRole::Moderator))->get(route('dashboard'))->assertDontSee(route('search'));
    $this->actingAs(make_user(UserRole::Moderator))->get(route('search', ['q' => 'x']))->assertStatus(400);
});
