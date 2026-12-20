<?php

use App\Enums\UserRole;
use App\Features\EditableUsernames;
use Laravel\Pennant\Feature;

function turn_on_editable_usernames(): void
{
    config(['app.readererer_feature_flags' => [EditableUsernames::class => ['enabled' => true]]]);
    Feature::flushCache();
}

function username_update(object $test, $actor, $user, string $username)
{
    return $test->actingAs($actor)->withSession(['auth.password_confirmed_at' => time()])
        ->patch(route('users.update', $user), ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'role' => $user->role->value, 'username' => $username]);
}

test('a moderator can change a user\'s username when the flag is on', function () {
    turn_on_editable_usernames();
    $user = make_user(UserRole::Member);
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)->get(route('users.edit', $user))->assertOk()->assertSee('name="username"', false);
    username_update($this, $moderator, $user, 'new.name')->assertSessionHasNoErrors();

    expect($user->fresh()->username)->toBe('new.name');
});

test('a username must be unique, including soft-deleted users, and may not look like an email address', function () {
    turn_on_editable_usernames();
    $user = make_user(UserRole::Member);
    $taken = make_user(UserRole::Member);
    $taken->delete();
    $admin = make_user(UserRole::Admin);

    username_update($this, $admin, $user, $taken->username)->assertSessionHasErrors('username');
    username_update($this, $admin, $user, 'someone@example.com')->assertSessionHasErrors('username');
    username_update($this, $admin, $user, $user->username)->assertSessionHasNoErrors();
});

test('usernames cannot be changed while the flag is off or by the user themselves', function () {
    $user = make_user(UserRole::Member);
    $original = $user->username;

    $this->actingAs(make_user(UserRole::Admin))->get(route('users.edit', $user))->assertOk()->assertDontSee('name="username"', false);
    username_update($this, make_user(UserRole::Admin), $user, 'new.name');
    expect($user->fresh()->username)->toBe($original);

    turn_on_editable_usernames();
    $this->actingAs($user)->get(route('users.edit', $user))->assertOk()->assertDontSee('name="username"', false);
    username_update($this, $user, $user, 'new.name');
    expect($user->fresh()->username)->toBe($original);
});
