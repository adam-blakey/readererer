<?php

use App\Enums\UserRole;
use App\Models\User;

test('confirm password screen can be rendered', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::Member, 'must_change_password' => false]))
        ->get('/confirm-password')
        ->assertOk()
        ->assertSee(__('Please confirm your password before continuing.'));
});

test('password can be confirmed', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::Member, 'must_change_password' => false]))
        ->post('/confirm-password', ['password' => 'password'])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('auth.password_confirmed_at');
});

test('password is not confirmed with an invalid password', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::Member, 'must_change_password' => false]))
        ->post('/confirm-password', ['password' => 'wrong-password'])
        ->assertSessionHasErrors('password');
});

test('a user with no email confirms their own password, not a shared login\'s', function () {
    User::factory()->create(['role' => UserRole::Ensemble, 'email' => null, 'password' => 'shared-password']);
    $admin = User::factory()->create(['role' => UserRole::Admin, 'email' => null, 'must_change_password' => false]);

    $this->actingAs($admin)
        ->post('/confirm-password', ['password' => 'shared-password'])
        ->assertSessionHasErrors('password');

    $this->actingAs($admin)
        ->post('/confirm-password', ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('auth.password_confirmed_at');
});
