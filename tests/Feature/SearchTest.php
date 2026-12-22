<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\Location;
use App\Models\Term;
use App\Models\User;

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

test('global search finds the one match a member may view among many they may not', function () {
    User::factory()->count(60)->create(['first_name' => 'Zed', 'role' => UserRole::Member]);
    $member = make_user(UserRole::Member, ['first_name' => 'Zed', 'last_name' => 'Mine', 'email' => 'zzzz.mine@example.com']);

    $this->actingAs($member)
        ->get(route('search', ['q' => 'zed']))
        ->assertOk()
        ->assertDontSee('No results found.')
        ->assertSee(route('users.show', $member));
});

test('global search finds a member\'s own date among many of other ensembles', function () {
    $member = make_user(UserRole::Member, ['setup_groups' => []]);
    join_ensemble($member, $own = Ensemble::factory()->create());
    $other = Ensemble::factory()->create();
    $term = Term::factory()->create();
    foreach (range(1, 60) as $i) {
        make_term_date($term, $other)->update(['name' => "Gala {$i}", 'setup_group_id' => null]);
    }
    make_term_date($term, $own)->update(['name' => 'Gala of ours', 'setup_group_id' => null]);

    $this->actingAs($member)->get(route('search', ['q' => 'Gala']))->assertOk()
        ->assertSee('Gala of ours')
        ->assertDontSee('Gala 1');
});

test('the ensemble page shows editing buttons only to those who may update it', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true]);
    $edit = route('ensembles.edit', $ensemble);

    $this->actingAs(make_user(UserRole::Moderator))->get(route('ensembles.show', $ensemble))
        ->assertOk()->assertDontSee($edit)->assertDontSee(route('ensembles.seating-plan.show', $ensemble));

    $this->actingAs(make_user(UserRole::Admin))->get(route('ensembles.show', $ensemble))
        ->assertOk()->assertSee($edit)->assertSee(route('ensembles.seating-plan.show', $ensemble));
});
