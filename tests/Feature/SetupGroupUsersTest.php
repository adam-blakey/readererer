<?php

use App\Enums\UserRole;
use App\Models\SetupGroup;
use Illuminate\Support\Facades\DB;

function make_setup_group(): SetupGroup
{
    return SetupGroup::create(['name' => 'Group A', 'week' => 1, 'color' => 'blue']);
}

test('the show page lists the users in the group', function () {
    $group = make_setup_group();
    make_user(UserRole::Member, ['first_name' => 'Zelda', 'setup_groups' => [$group->id]]);
    make_user(UserRole::Member, ['first_name' => 'Outsider', 'setup_groups' => []]);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('setupgroups.show', $group))
        ->assertOk()
        ->assertSee('Zelda')
        ->assertDontSee('Outsider');
});

test('the edit form offers a users field', function () {
    $group = make_setup_group();

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('setupgroups.edit', $group))
        ->assertOk()
        ->assertSee('name="members[]"', false);
});

test('updating adds and removes users', function () {
    $group = make_setup_group();
    $kept = make_user(UserRole::Member, ['setup_groups' => [$group->id]]);
    $removed = make_user(UserRole::Member, ['setup_groups' => [$group->id]]);
    $added = make_user(UserRole::Member, ['setup_groups' => []]);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('setupgroups.update', $group), [
            'name' => 'Group A', 'week' => 1, 'color' => 'blue',
            'members' => [$kept->id, $added->id],
        ])->assertRedirect();

    expect($kept->fresh()->setup_groups->modelKeys())->toBe([$group->id])
        ->and($added->fresh()->setup_groups->modelKeys())->toBe([$group->id])
        ->and($removed->fresh()->setup_groups)->toBeEmpty();
});

test('unknown user ids are rejected', function () {
    $group = make_setup_group();

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('setupgroups.update', $group), [
            'name' => 'Group A', 'week' => 1, 'color' => 'blue', 'members' => [999999],
        ])->assertSessionHasErrors('members.0');
});

test('only admins can change a group users', function () {
    $group = make_setup_group();
    $user = make_user(UserRole::Member, ['setup_groups' => []]);

    $this->actingAs(make_user(UserRole::Moderator))
        ->patch(route('setupgroups.update', $group), [
            'name' => 'Group A', 'week' => 1, 'color' => 'blue', 'members' => [$user->id],
        ])->assertForbidden();

    expect($user->fresh()->setup_groups)->toBeEmpty();
});

test('archived users cannot be added as members or van drivers', function (string $route) {
    $group = make_setup_group();
    $archived = make_user(UserRole::Member, ['setup_groups' => []]);
    $archived->delete();

    $request = $this->actingAs(make_user(UserRole::Admin));
    $data = ['name' => 'Group A', 'week' => 1, 'color' => 'blue', 'members' => [$archived->id], 'van_drivers' => [$archived->id]];
    ($route === 'store' ? $request->post(route('setupgroups.store'), $data) : $request->patch(route('setupgroups.update', $group), $data))
        ->assertSessionHasErrors(['members.0', 'van_drivers.0']);

    expect(DB::table('setup_group_user')->where('user_id', $archived->id)->exists())->toBeFalse()
        ->and(DB::table('setup_group_van_driver')->where('user_id', $archived->id)->exists())->toBeFalse();
})->with(['store', 'update']);

test('saving a setup group keeps archived members and van drivers, which the form cannot list', function () {
    config(['app.readererer_van_drivers' => true]);
    $group = make_setup_group();
    $visible = make_user(UserRole::Member, ['setup_groups' => []]);
    $archived = make_user(UserRole::Member, ['setup_groups' => []]);
    $group->members()->attach([$visible->id, $archived->id]);
    $group->van_drivers()->attach([$visible->id, $archived->id]);
    $archived->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('setupgroups.update', $group), [
            'name' => 'Group A', 'week' => 1, 'color' => 'blue',
            'members' => [$visible->id], 'van_drivers' => [$visible->id],
        ])->assertSessionHasNoErrors()->assertRedirect();

    $archived->restore();

    expect($group->members()->pluck('users.id')->all())->toEqualCanonicalizing([$visible->id, $archived->id])
        ->and($group->van_drivers()->pluck('users.id')->all())->toEqualCanonicalizing([$visible->id, $archived->id]);
});
