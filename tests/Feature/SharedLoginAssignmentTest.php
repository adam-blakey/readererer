<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use Illuminate\Support\Facades\DB;

test('a shared ensemble login cannot be made an ensemble admin', function () {
    $ensemble = Ensemble::factory()->create();
    $login = make_user(UserRole::Ensemble, ['first_name' => 'Sharedlogin']);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('ensembles.edit', $ensemble))
        ->assertDontSee('Sharedlogin');

    $this->patch(route('ensembles.update', $ensemble), [
        'name' => $ensemble->name,
        'slug' => $ensemble->slug,
        'admins' => [$login->id],
    ])->assertSessionHasErrors('admins.0');

    expect($ensemble->admins()->count())->toBe(0);
});

test('a shared ensemble login cannot join a setup group or drive its van', function () {
    $login = make_user(UserRole::Ensemble, ['first_name' => 'Sharedlogin']);
    make_user(UserRole::Member, ['first_name' => 'Realmember']);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('setupgroups.create'))
        ->assertSee('Realmember')
        ->assertDontSee('Sharedlogin');

    $this->post(route('setupgroups.store'), [
        'name' => 'Group A',
        'color' => 'blue',
        'members' => [$login->id],
        'van_drivers' => [$login->id],
    ])->assertSessionHasErrors(['members.0', 'van_drivers.0']);
});

test('a shared ensemble login keeps no setup group when its user is saved', function () {
    $setupGroup = SetupGroup::factory()->create();
    $login = make_user(UserRole::Ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.edit', $login))
        ->assertDontSee('name="setup_group"', false);

    $this->patch(route('users.update', $login), [
        'first_name' => $login->first_name,
        'last_name' => $login->last_name,
        'setup_group' => $setupGroup->id,
    ]);

    expect($login->refresh()->setup_group_id)->toBeNull();
});

test('a shared ensemble login cannot be a date\'s van driver', function () {
    $login = make_user(UserRole::Ensemble, ['first_name' => 'Sharedlogin']);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.create'))
        ->assertDontSee('Sharedlogin');

    $this->post(route('terms.store'), [
        'name' => 'Spring 2026',
        'slug' => 'spring-2026',
        'term_dates' => [[
            'start_datetime' => '2026-01-05 19:00:00',
            'end_datetime' => '2026-01-05 21:00:00',
            'van_driver_id' => $login->id,
        ]],
    ])->assertSessionHasErrors('term_dates.0.van_driver_id');
});

test('shared ensemble logins are left out of the users list and cannot be added to an ensemble', function () {
    $ensemble = Ensemble::factory()->create();
    $login = make_user(UserRole::Ensemble, ['first_name' => 'Sharedlogin']);
    make_user(UserRole::Member, ['first_name' => 'Realmember']);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.index'))
        ->assertSee('Realmember')
        ->assertDontSee('Sharedlogin');

    $this->post(route('ensembles.members.store', $ensemble), [
        'user_id' => $login->id,
        'instrument_family_id' => make_instrument_family()->id,
    ])->assertSessionHasErrors('user_id');
});

test('the migration takes shared ensemble logins out of admin lists, setup groups and van rotas', function () {
    $ensemble = Ensemble::factory()->create();
    $setupGroup = SetupGroup::factory()->create();
    $login = make_user(UserRole::Ensemble);
    $member = make_user(UserRole::Member, ['setup_group_id' => $setupGroup->id]);
    $date = make_term_date();
    DB::table('users')->where('id', $login->id)->update(['setup_group_id' => $setupGroup->id]);
    DB::table('ensemble_admins')->insert([['ensemble_id' => $ensemble->id, 'admin_id' => $login->id], ['ensemble_id' => $ensemble->id, 'admin_id' => $member->id]]);
    $setupGroup->van_drivers()->attach([$login->id => ['sort' => 1], $member->id => ['sort' => 2]]);
    DB::table('term_dates')->where('id', $date->id)->update(['van_driver_id' => $login->id]);

    (require database_path('migrations/2026_11_30_000000_remove_shared_logins_from_admins_and_setup_groups.php'))->up();

    expect($ensemble->admins()->pluck('users.id')->all())->toBe([$member->id]);
    expect($setupGroup->van_drivers()->pluck('users.id')->all())->toBe([$member->id]);
    expect($login->refresh()->setup_group_id)->toBeNull();
    expect($member->refresh()->setup_group_id)->toBe($setupGroup->id);
    expect($date->refresh()->van_driver_id)->toBeNull();
});
