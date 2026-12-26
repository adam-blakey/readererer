<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use App\Models\User;
use App\Models\UserEnsemble;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

test('the user index, create form and show page render', function () {
    $viewer = make_user(UserRole::Moderator);
    $shown = make_user(UserRole::Member);

    $this->actingAs($viewer)->get(route('users.index'))->assertOk();
    $this->actingAs($viewer)->get(route('users.create'))->assertOk();
    $this->actingAs($viewer)->get(route('users.show', $shown))->assertOk();
});

test('a user can be created with a generated username', function () {
    $setupGroup = SetupGroup::factory()->create();

    $response = $this->actingAs(make_user(UserRole::Admin))->post(route('users.store'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'role' => UserRole::Member->value,
        'setup_groups' => [$setupGroup->id],
    ]);

    $user = User::where('email', 'ada@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->username)->toBe('ada.lovelace');
    expect($user->role)->toBe(UserRole::Member);
    expect($user->setup_groups->modelKeys())->toBe([$setupGroup->id]);
    expect($user->must_change_password)->toBeTrue();
    $response->assertRedirect(route('users.show', $user));
});

test('a user can be created without a setup group', function () {
    $response = $this->actingAs(make_user(UserRole::Admin))->post(route('users.store'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'role' => UserRole::Member->value,
        'setup_groups' => [],
    ]);

    $response->assertSessionHasNoErrors();

    $user = User::where('email', 'ada@example.com')->first();
    expect($user)->not->toBeNull();
    expect($user->setup_groups)->toBeEmpty();
});

test('creating a user requires names and rejects an unknown setup group', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.store'), [
            'email' => 'ada@example.com',
            'setup_groups' => [999999],
        ])
        ->assertSessionHasErrors(['first_name', 'last_name', 'role', 'setup_groups.0']);
});

test('creating a user rejects a duplicate email address', function () {
    make_user(UserRole::Member, ['email' => 'ada@example.com']);
    $setupGroup = SetupGroup::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'role' => UserRole::Member->value,
            'setup_groups' => [$setupGroup->id],
        ])
        ->assertSessionHasErrors('email');

    expect(User::where('email', 'ada@example.com')->count())->toBe(1);
});

test('creating a user rejects a malformed email address but does not require one', function () {
    $setupGroup = SetupGroup::factory()->create();
    $admin = make_user(UserRole::Admin);

    $base = [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'role' => UserRole::Member->value,
        'setup_groups' => [$setupGroup->id],
    ];

    $this->actingAs($admin)
        ->post(route('users.store'), array_merge($base, ['email' => 'not-an-email']))
        ->assertSessionHasErrors('email');

    expect(User::where('first_name', 'Ada')->exists())->toBeFalse();

    $this->actingAs($admin)
        ->post(route('users.store'), $base)
        ->assertSessionDoesntHaveErrors();

    expect(User::where('first_name', 'Ada')->value('email'))->toBeNull();
});

test('two users with the same name get distinct usernames', function () {
    $setupGroup = SetupGroup::factory()->create();
    $admin = make_user(UserRole::Admin);

    foreach (['ada@example.com', 'ada2@example.com'] as $email) {
        $this->actingAs($admin)->post(route('users.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => $email,
            'role' => UserRole::Member->value,
            'setup_groups' => [$setupGroup->id],
        ]);
    }

    expect(User::where('email', 'ada@example.com')->first()->username)->toBe('ada.lovelace');
    expect(User::where('email', 'ada2@example.com')->first()->username)->toBe('ada.lovelace.2');
});

test('creating a user rejects an invalid role', function () {
    $setupGroup = SetupGroup::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.store'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'role' => 99,
            'setup_groups' => [$setupGroup->id],
        ])
        ->assertSessionHasErrors('role');
});

test('a user can be updated including their setup group', function () {
    $setupGroup = SetupGroup::factory()->create();
    $user = make_user(UserRole::Member);

    $response = $this->actingAs(make_user(UserRole::Admin))->patch(route('users.update', $user), [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'role' => UserRole::Moderator->value,
        'setup_groups' => [$setupGroup->id],
    ]);

    $response->assertRedirect(route('users.show', $user));

    $user->refresh();
    expect($user->first_name)->toBe('Grace');
    expect($user->last_name)->toBe('Hopper');
    expect($user->email)->toBe('grace@example.com');
    expect($user->role)->toBe(UserRole::Moderator);
    expect($user->setup_groups->modelKeys())->toBe([$setupGroup->id]);
});

test('a user\'s setup group can be cleared', function () {
    $setupGroup = SetupGroup::factory()->create();
    $user = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('users.update', $user), [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'role' => $user->role->value,
            'setup_groups' => [],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.show', $user));

    expect($user->fresh()->setup_groups)->toBeEmpty();
});

test('updating a user rejects another user\'s email address', function () {
    make_user(UserRole::Member, ['email' => 'taken@example.com']);
    $setupGroup = SetupGroup::factory()->create();
    $user = make_user(UserRole::Member, ['email' => 'original@example.com']);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('users.update', $user), [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => 'taken@example.com',
            'role' => UserRole::Member->value,
            'setup_groups' => [$setupGroup->id],
        ])
        ->assertSessionHasErrors('email');

    expect($user->fresh()->email)->toBe('original@example.com');
});

test('a user may keep their own email address when updated', function () {
    $setupGroup = SetupGroup::factory()->create();
    $user = make_user(UserRole::Member, ['email' => 'ada@example.com']);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('users.update', $user), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'role' => UserRole::Member->value,
            'setup_groups' => [$setupGroup->id],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.show', $user));
});

test('an invalid update leaves the user untouched', function () {
    $user = make_user(UserRole::Member, ['first_name' => 'Ada', 'email' => 'ada@example.com']);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('users.update', $user), [
            'first_name' => 'Grace',
            'last_name' => 'Hopper',
            'email' => 'not-an-email',
            'role' => 99,
            'setup_groups' => [999999],
        ])
        ->assertSessionHasErrors(['email', 'role', 'setup_groups.0']);

    expect($user->fresh()->first_name)->toBe('Ada');
    expect($user->fresh()->email)->toBe('ada@example.com');
});

test('the show page for a soft-deleted user is not found', function () {
    $user = make_user(UserRole::Member);
    $user->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.show', $user->id))
        ->assertNotFound();
});

test('a user can be soft deleted and restored through the endpoints', function () {
    // Regression: a declared `deleted_at` property shadowed the attribute and broke these endpoints.
    $user = make_user(UserRole::Member);
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->delete(route('users.destroy', $user))->assertRedirect();
    expect(User::find($user->id))->toBeNull();
    expect(User::withTrashed()->find($user->id))->not->toBeNull();

    $this->actingAs($admin)->patch(route('users.restore', $user->id))->assertRedirect();
    expect(User::find($user->id))->not->toBeNull();
});

test('the user edit form renders', function () {
    $user = make_user(UserRole::Member);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.edit', $user))
        ->assertOk();
});

test('the user edit page renders for a user with a setup group and ensembles', function () {
    $setupGroup = SetupGroup::factory()->create();
    $user = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id]]);
    $ensemble = Ensemble::factory()->create();
    join_ensemble($user, $ensemble, make_instrument_family('Strings'), 'A', '1');

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.edit', $user))
        ->assertOk()
        ->assertSee('Add to ensemble')
        ->assertSee($ensemble->name)
        ->assertSee('Setup group');
});

test('the user edit page renders when the user has no setup group or ensembles', function () {
    $user = make_user(UserRole::Member);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.edit', $user))
        ->assertOk()
        ->assertSee('not a member of any ensembles');
});

test('the user edit page has one divider when no additional fields are shown', function (array $shown, int $dividers) {
    config(['app.readererer_shown_user_fields' => $shown]);

    $html = $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.edit', make_user(UserRole::Member)))
        ->assertOk()
        ->getContent();

    expect(substr_count($html, '<hr />'))->toBe($dividers);
})->with([
    'no additional fields' => [[], 1],
    'all additional fields' => [array_keys(User::OPTIONAL_FIELDS), 2],
]);

test('the user edit page offers every setup group in an optional multiple select', function () {
    [$chosen, $other] = SetupGroup::factory(2)->create();
    $user = make_user(UserRole::Member, ['setup_groups' => [$chosen->id]]);

    $html = $this->actingAs(make_user(UserRole::Admin))
        ->get(route('users.edit', $user))
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/<select[^>]*name="setup_groups\[\]"[^>]*\bmultiple\b(?![^>]*\brequired\b)[^>]*>/')
        ->toMatch('/<option value="'.$chosen->id.'"\s+selected/')
        ->toMatch('/<option value="'.$other->id.'"\s*>/');
});

test('a user can be put in several setup groups and taken out of all of them', function () {
    $groups = SetupGroup::factory(2)->create();
    $user = make_user(UserRole::Member, ['setup_groups' => []]);
    $admin = make_user(UserRole::Admin);
    $update = fn (array $attributes) => $this->actingAs($admin)
        ->patch(route('users.update', $user), ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'role' => $user->role->value] + $attributes)
        ->assertSessionHasNoErrors();

    $update(['setup_groups' => $groups->modelKeys()]);
    expect($user->fresh()->setup_groups->modelKeys())->toEqualCanonicalizing($groups->modelKeys());

    $update([]);
    expect($user->fresh()->setup_groups)->toBeEmpty();
});

test('a user can be added to an ensemble from the edit page', function () {
    $user = make_user(UserRole::Member);
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true]);
    $instrumentFamily = make_instrument_family('Brass');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.ensembles.store', $user), [
            'ensemble_id' => $ensemble->id,
            'instrument_family_id' => $instrumentFamily->id,
            'seat_row' => 'B',
            'seat_column' => '2',
        ])
        ->assertRedirect();

    $pivot = $user->fresh()->ensembles->firstWhere('id', $ensemble->id)?->pivot;
    expect($pivot)->not->toBeNull();
    expect($pivot->instrument_family_id)->toBe($instrumentFamily->id);
    expect($pivot->seat_row)->toBe('B');
    expect($pivot->seat_column)->toBe('2');
});

test('adding a user to a seating-plan-disabled ensemble from the edit page ignores the seat', function () {
    $user = make_user(UserRole::Member);
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => false]);
    $instrumentFamily = make_instrument_family('Brass');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.ensembles.store', $user), [
            'ensemble_id' => $ensemble->id,
            'instrument_family_id' => $instrumentFamily->id,
            'seat_row' => 'B',
            'seat_column' => '2',
        ])
        ->assertRedirect();

    $pivot = $user->fresh()->ensembles->firstWhere('id', $ensemble->id)?->pivot;
    expect($pivot->instrument_family_id)->toBe($instrumentFamily->id);
    expect($pivot->seat_row)->toBeNull();
    expect($pivot->seat_column)->toBeNull();
});

test('adding a user to an ensemble they already belong to does not duplicate the membership', function () {
    $user = make_user(UserRole::Member);
    $ensemble = Ensemble::factory()->create();
    $instrumentFamily = make_instrument_family('Woodwind');
    join_ensemble($user, $ensemble, $instrumentFamily);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.ensembles.store', $user), [
            'ensemble_id' => $ensemble->id,
            'instrument_family_id' => $instrumentFamily->id,
        ])
        ->assertRedirect();

    expect($user->fresh()->ensembles()->where('ensembles.id', $ensemble->id)->count())->toBe(1);
});

test('adding a user to an ensemble validates the input', function () {
    $user = make_user(UserRole::Member);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.ensembles.store', $user), [
            'ensemble_id' => 999999,
            'instrument_family_id' => 999999,
        ])
        ->assertSessionHasErrors(['ensemble_id', 'instrument_family_id']);
});

test('a user can be removed from an ensemble from the edit page', function () {
    $user = make_user(UserRole::Member);
    $ensemble = Ensemble::factory()->create();
    join_ensemble($user, $ensemble, make_instrument_family('Percussion'));

    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('users.ensembles.destroy', ['user' => $user, 'ensemble' => $ensemble]))
        ->assertRedirect();

    expect($user->fresh()->ensembles->contains('id', $ensemble->id))->toBeFalse();
});

test('ensemble logins and members cannot manage users', function (UserRole $role) {
    $actor = make_user($role);
    $target = make_user(UserRole::Member);
    $ensemble = Ensemble::factory()->create();
    join_ensemble($target, $ensemble);
    $payload = ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.com', 'role' => UserRole::Admin->value];

    $this->actingAs($actor)->get(route('users.index'))->assertForbidden();
    $this->actingAs($actor)->post(route('users.store'), $payload)->assertForbidden();
    $this->actingAs($actor)->patch(route('users.update', $target), $payload)->assertForbidden();
    $this->actingAs($actor)->delete(route('users.destroy', $target))->assertForbidden();
    $this->actingAs($actor)->delete(route('users.ensembles.destroy', [$target, $ensemble]))->assertForbidden();

    expect($actor->fresh()->role)->toBe($role);
    expect($target->fresh()->trashed())->toBeFalse();
    expect($target->fresh()->ensembles)->toHaveCount(1);
})->with([UserRole::Ensemble, UserRole::Member]);

test('members can view and edit their own details but not their role, setup group or ensembles', function () {
    $member = make_user(UserRole::Member);
    $other = make_user(UserRole::Member);
    $group = SetupGroup::factory()->create();
    $ensemble = Ensemble::factory()->create();
    join_ensemble($member, $ensemble);
    config(['app.readererer_setup_groups' => true]);

    $this->actingAs($member)->get(route('users.show', $member))->assertOk()->assertSee(__('My profile'));
    $this->actingAs($member)->get(route('users.edit', $member))
        ->assertOk()
        ->assertDontSee('name="role"', false)
        ->assertDontSee('name="setup_groups[]"', false)
        ->assertDontSee(__('Add to ensemble'));
    $this->actingAs($member)->get(route('users.show', $other))->assertForbidden();
    $this->actingAs($member)->get(route('users.edit', $other))->assertForbidden();

    $this->actingAs($member)->patch(route('users.update', $member), [
        'first_name' => 'New',
        'last_name' => 'Name',
        'email' => $member->email,
        'role' => UserRole::Admin->value,
        'setup_groups' => [$group->id],
    ])->assertRedirect(route('users.show', $member));

    $member->refresh();
    expect($member->first_name)->toBe('New')
        ->and($member->role)->toBe(UserRole::Member)
        ->and($member->setup_groups)->toBeEmpty();

    $this->actingAs($member)->delete(route('users.ensembles.destroy', [$member, $ensemble]))->assertForbidden();
    $this->actingAs($member)->post(route('users.ensembles.store', $member), ['ensemble_id' => $ensemble->id])->assertForbidden();
    expect($member->fresh()->ensembles)->toHaveCount(1);
});

test('ensemble logins cannot view or edit their own details', function () {
    $login = make_user(UserRole::Ensemble);

    $this->actingAs($login)->get(route('users.show', $login))->assertNotFound();
    $this->actingAs($login)->get(route('users.edit', $login))->assertNotFound();
});

test('moderators cannot grant the moderator or admin role', function (UserRole $role) {
    $moderator = make_user(UserRole::Moderator);
    $member = make_user(UserRole::Member);
    $payload = ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.com', 'role' => $role->value];

    $this->actingAs($moderator)->patch(route('users.update', $member), $payload)->assertSessionHasErrors('role');
    $this->actingAs($moderator)->post(route('users.store'), $payload)->assertSessionHasErrors('role');
    $this->actingAs($moderator)->get(route('users.edit', $member))->assertOk()->assertDontSee('<option value="'.$role->value.'"', false);
    $this->actingAs($moderator)->get(route('users.create'))->assertOk()->assertDontSee('<option value="'.$role->value.'"', false);

    expect($member->fresh()->role)->toBe(UserRole::Member)
        ->and(User::where('email', 'a@example.com')->exists())->toBeFalse();
})->with([UserRole::Moderator, UserRole::Admin]);

test('moderators cannot edit or archive other moderators or admins, so cannot take over their account through its email address', function (UserRole $role) {
    $moderator = make_user(UserRole::Moderator);
    $target = make_user($role, ['email' => 'peer@example.com']);
    $payload = ['first_name' => 'A', 'last_name' => 'B', 'email' => $moderator->email, 'role' => UserRole::Member->value];

    $this->actingAs($moderator)->get(route('users.edit', $target))->assertForbidden();
    $this->actingAs($moderator)->patch(route('users.update', $target), $payload)->assertForbidden();
    $this->actingAs($moderator)->delete(route('users.destroy', $target))->assertForbidden();
    $this->actingAs($moderator)->delete(route('users.ensembles.destroy', [$target, Ensemble::factory()->create()]))->assertForbidden();

    $target->refresh();
    expect($target->email)->toBe('peer@example.com')
        ->and($target->role)->toBe($role)
        ->and($target->trashed())->toBeFalse();
})->with([UserRole::Moderator, UserRole::Admin]);

test('moderators can edit and archive members and guests', function (UserRole $role) {
    $moderator = make_user(UserRole::Moderator);
    $target = make_user($role);

    $this->actingAs($moderator)->patch(route('users.update', $target), [
        'first_name' => 'New', 'last_name' => 'Name', 'email' => $target->email, 'role' => UserRole::Member->value,
    ])->assertSessionHasNoErrors()->assertRedirect(route('users.show', $target));
    expect($target->fresh())->first_name->toBe('New')->role->toBe(UserRole::Member);

    $this->actingAs($moderator)->delete(route('users.destroy', $target))->assertRedirect();
    expect($target->fresh()->trashed())->toBeTrue();
})->with([UserRole::Member, UserRole::Guest]);

test('admins can edit and archive other admins', function () {
    $admin = make_user(UserRole::Admin);
    $other = make_user(UserRole::Admin);

    $this->actingAs($admin)->patch(route('users.update', $other), [
        'first_name' => 'New', 'last_name' => 'Name', 'email' => $other->email, 'role' => UserRole::Moderator->value,
    ])->assertSessionHasNoErrors();
    expect($other->fresh())->first_name->toBe('New')->role->toBe(UserRole::Moderator);

    $other->update(['role' => UserRole::Admin]);
    $this->actingAs($admin)->delete(route('users.destroy', $other))->assertRedirect();
    expect($other->fresh()->trashed())->toBeTrue();
});

test('nobody can archive themselves', function (UserRole $role) {
    make_user(UserRole::Admin);
    $actor = make_user($role);

    $this->actingAs($actor)->delete(route('users.destroy', $actor))->assertForbidden();

    expect($actor->fresh()->trashed())->toBeFalse();
})->with([UserRole::Moderator, UserRole::Admin]);

test('the last admin cannot be archived', function () {
    $last = make_user(UserRole::Admin);
    $archived = make_user(UserRole::Admin);
    $archived->delete();

    expect(Gate::forUser($archived)->denies('delete', $last))->toBeTrue();
});

test('an admin can be archived while another admin remains', function () {
    $admin = make_user(UserRole::Admin);
    $other = make_user(UserRole::Admin);
    make_user(UserRole::Admin)->delete();

    $this->actingAs($other)->delete(route('users.destroy', $admin))->assertRedirect();

    expect($admin->fresh()->trashed())->toBeTrue();
});

test('moderators can edit their own profile, setup groups and ensembles but not their own role', function () {
    config(['app.readererer_setup_groups' => true]);
    $moderator = make_user(UserRole::Moderator, ['setup_groups' => []]);
    $group = SetupGroup::factory()->create();
    $ensemble = Ensemble::factory()->create();

    $this->actingAs($moderator)->patch(route('users.update', $moderator), [
        'first_name' => 'New', 'last_name' => 'Name', 'email' => $moderator->email, 'role' => UserRole::Admin->value, 'setup_groups' => [$group->id],
    ])->assertSessionHasNoErrors()->assertRedirect(route('users.show', $moderator));
    $this->actingAs($moderator)->post(route('users.ensembles.store', $moderator), [
        'ensemble_id' => $ensemble->id, 'instrument_family_id' => make_instrument_family()->id,
    ])->assertRedirect();

    $moderator->refresh();
    expect($moderator->first_name)->toBe('New')
        ->and($moderator->role)->toBe(UserRole::Moderator)
        ->and($moderator->setup_groups->modelKeys())->toBe([$group->id])
        ->and($moderator->ensembles->modelKeys())->toBe([$ensemble->id]);
});

test('the users list and a user\'s page only offer the edit and archive buttons a moderator may use', function () {
    $moderator = make_user(UserRole::Moderator);
    $peer = make_user(UserRole::Moderator);
    $member = make_user(UserRole::Member);

    $html = $this->actingAs($moderator)->get(route('users.index'))->assertOk()->getContent();
    expect($html)->toContain('href="'.route('users.edit', $member).'"')
        ->not->toContain('href="'.route('users.edit', $peer).'"')
        ->toMatch('/action="'.preg_quote(route('users.destroy', $member), '/').'".*?<button type="submit" class="btn-outline-danger btn btn-sm">/s')
        ->toMatch('/action="'.preg_quote(route('users.destroy', $peer), '/').'".*?<button type="submit" class="btn-outline-danger btn btn-sm opacity-50 pointer-events-none cursor-not-allowed">/s');

    $this->actingAs($moderator)->get(route('users.show', $peer))->assertOk()->assertDontSee('href="'.route('users.edit', $peer).'"', false);
    $this->actingAs($moderator)->get(route('users.show', $member))->assertOk()->assertSee('href="'.route('users.edit', $member).'"', false);
});

test('users cannot change their own role', function (UserRole $role) {
    $actor = make_user($role);

    $this->actingAs($actor)->get(route('users.edit', $actor))
        ->assertOk()
        ->assertDontSee('name="role"', false)
        ->assertSee('You cannot change your own role.');

    $this->actingAs($actor)
        ->patch(route('users.update', $actor), ['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.com', 'role' => UserRole::Member->value])
        ->assertRedirect(route('users.show', $actor));

    expect($actor->fresh()->role)->toBe($role)
        ->and($actor->fresh()->first_name)->toBe('A');
})->with([UserRole::Admin, UserRole::Moderator]);

test('creating a user retries with a fresh username if the generated one is taken meanwhile', function () {
    $raced = false;
    DB::listen(function (QueryExecuted $query) use (&$raced) {
        if (! $raced && in_array('ada.lovelace', $query->bindings, true)) {
            $raced = true;
            make_user(UserRole::Member, ['username' => 'ada.lovelace']);
        }
    });

    $this->actingAs(make_user(UserRole::Admin))->post(route('users.store'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'role' => UserRole::Member->value,
    ])->assertRedirect();

    expect($raced)->toBeTrue();
    expect(User::where('email', 'ada@example.com')->value('username'))->toBe('ada.lovelace.2');
});

test('the user show page displays the setup group, van driver groups and personal details', function () {
    $setupGroup = SetupGroup::factory()->create(['name' => 'Group Alpha']);
    $driverGroup = SetupGroup::factory()->create(['name' => 'Group Beta']);
    $user = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id], 'date_of_birth' => '1990-03-04']);
    $driverGroup->van_drivers()->attach($user);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('users.show', $user))
        ->assertOk()
        ->assertSee('Group Alpha')
        ->assertSee('Group Beta')
        ->assertSee('4 March 1990');
});

test('the user edit form saves contact details, date of birth and permissions', function () {
    $setupGroup = SetupGroup::factory()->create();
    $user = make_user(UserRole::Member);
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('users.edit', $user))
        ->assertOk()
        ->assertSee('name="phone_number"', false)
        ->assertSee('name="date_of_birth"', false);

    $this->actingAs($admin)->patch(route('users.update', $user), [
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'role' => $user->role->value,
        'setup_groups' => [$setupGroup->id],
        'phone_number' => '07700 900123',
        'address_city' => 'Leeds',
        'emergency_contact_name' => 'Pat Doe',
        'date_of_birth' => '1990-03-04',
        'has_photo_permission' => '1',
        'is_gift_aiding_subs' => '0',
    ])->assertSessionHasNoErrors()->assertRedirect(route('users.show', $user));

    $user->refresh();
    expect($user->setup_groups->modelKeys())->toBe([$setupGroup->id]);
    expect($user->phone_number)->toBe('07700 900123');
    expect($user->address_city)->toBe('Leeds');
    expect($user->emergency_contact_name)->toBe('Pat Doe');
    expect($user->date_of_birth->toDateString())->toBe('1990-03-04');
    expect($user->has_photo_permission)->toBeTrue();
    expect($user->is_gift_aiding_subs)->toBeFalse();
});

test('the users index lists ensembles and filters by ensemble', function () {
    $strings = Ensemble::factory()->create(['name' => 'String Orchestra']);
    $winds = Ensemble::factory()->create(['name' => 'Wind Band']);
    User::factory()->create(['first_name' => 'Violist1'])->ensembles()->attach($strings);
    User::factory()->create(['first_name' => 'Oboist1'])->ensembles()->attach($winds);
    User::factory()->create(['first_name' => 'Loner1']);
    $admin = make_user(UserRole::Admin);
    $admin->ensembles()->attach($strings);
    $this->actingAs($admin);

    $this->get(route('users.index'))
        ->assertOk()
        ->assertSee(__('All ensembles'))
        ->assertSee(__('Select all'))
        ->assertSee(__('No ensemble'))
        ->assertSee(['Violist1', 'Oboist1', 'Loner1']);

    $this->get(route('users.index', ['ensembles' => [$strings->id]]))
        ->assertSee('Violist1')->assertDontSee('Oboist1')->assertDontSee('Loner1');

    $this->get(route('users.index', ['ensembles' => ['none']]))
        ->assertSee('Loner1')->assertDontSee('Violist1')->assertDontSee('Oboist1');

    $this->get(route('users.index', ['ensembles' => [$winds->id, 'none']]))
        ->assertSee(['Oboist1', 'Loner1'])->assertDontSee('Violist1');

    $this->get(route('users.index', ['ensembles' => [$strings->id, $winds->id, 'none']]))
        ->assertSee(['Violist1', 'Oboist1', 'Loner1']);

    $this->get(route('users.index', ['ensembles' => ['junk']]))
        ->assertSee(['Violist1', 'Oboist1', 'Loner1']);
});

test('the users index lists each user\'s setup groups and the groups they drive the van for', function () {
    config(['app.readererer_setup_groups' => true, 'app.readererer_van_drivers' => true]);
    [$first, $second, $driven] = SetupGroup::factory(3)->sequence(['name' => 'Group North'], ['name' => 'Group South'], ['name' => 'Group West'])->create();
    $member = make_user(UserRole::Member, ['setup_groups' => [$first->id, $second->id]]);
    $driven->van_drivers()->attach($member->id, ['sort' => 0]);

    $this->actingAs(make_user(UserRole::Admin, ['setup_groups' => []]))->get(route('users.index'))
        ->assertOk()
        ->assertSee([__('Setup groups'), __('Van driver groups'), 'Group North', 'Group South', 'Group West']);

    config(['app.readererer_van_drivers' => false]);

    $this->get(route('users.index'))->assertSee('Group North')->assertDontSee([__('Van driver groups'), 'Group West']);
});

test('a new user can be added to an ensemble with a seat', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true]);
    $family = make_instrument_family('Brass');
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('users.create'))->assertOk()
        ->assertSee('name="ensemble"', false)
        ->assertDontSee('name="username"', false)
        ->assertSee('data-show-when="field-ensemble" data-show-values="'.$ensemble->id.'"', false);
    expect(substr_count($this->get(route('users.create'))->getContent(), 'data-show-when="field-ensemble"'))->toBe(3);

    $this->actingAs($admin)->post(route('users.store'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'role' => UserRole::Member->value,
        'ensemble' => $ensemble->id,
        'instrument_family' => $family->id,
        'seat_row' => 'B',
        'seat_column' => '3',
    ])->assertSessionHasNoErrors();

    $pivot = User::where('email', 'ada@example.com')->first()->ensembles->sole()->pivot;
    expect($pivot->ensemble_id)->toBe($ensemble->id)
        ->and($pivot->instrument_family_id)->toBe($family->id)
        ->and([$pivot->seat_row, $pivot->seat_column])->toBe(['B', '3']);
});

test('a user is not created when adding them to their ensemble fails', function () {
    $payload = [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'role' => UserRole::Member->value,
        'ensemble' => Ensemble::factory()->create()->id,
        'instrument_family' => make_instrument_family()->id,
    ];
    UserEnsemble::creating(fn () => throw new RuntimeException('The database is locked'));

    $this->actingAs(make_user(UserRole::Admin))->post(route('users.store'), $payload)->assertServerError();

    expect(User::where('email', 'ada@example.com')->exists())->toBeFalse();
});

test('a seat is ignored for an ensemble without a seating plan', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => false]);

    $this->actingAs(make_user(UserRole::Admin))->post(route('users.store'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'role' => UserRole::Member->value,
        'ensemble' => $ensemble->id,
        'instrument_family' => make_instrument_family()->id,
        'seat_row' => 'B',
        'seat_column' => '3',
    ])->assertSessionHasNoErrors();

    $pivot = User::where('email', 'ada@example.com')->first()->ensembles->sole()->pivot;
    expect([$pivot->seat_row, $pivot->seat_column])->toBe([null, null]);
});

test('choosing an ensemble for a new user needs an instrument family', function () {

    $this->actingAs(make_user(UserRole::Admin))->post(route('users.store'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'role' => UserRole::Member->value,
        'ensemble' => Ensemble::factory()->create()->id,
    ])->assertSessionHasErrors('instrument_family');
});

test('saving a user keeps links to archived setup groups, which the form cannot list', function () {
    $visible = SetupGroup::factory()->create();
    $archived = SetupGroup::factory()->create();
    $user = make_user(UserRole::Member, ['setup_groups' => [$visible->id, $archived->id]]);
    $archived->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('users.update', $user), [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'role' => $user->role->value,
            'setup_groups' => [$visible->id],
        ])->assertSessionHasNoErrors();

    $archived->restore();

    expect($user->setup_groups()->pluck('setup_groups.id')->all())->toEqualCanonicalizing([$visible->id, $archived->id]);
});
