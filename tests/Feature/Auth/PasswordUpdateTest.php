<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('password can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->put('/password', [
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
});

test('the new password must differ from the current one', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('password.edit'))
        ->put('/password', [
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
        ->assertSessionHasErrors('password');
});

test('the change password page never asks for the current password and is linked from the user menu', function () {
    $this->actingAs(make_user())
        ->get(route('password.edit'))
        ->assertOk()
        ->assertDontSee('name="current_password"', false)
        ->assertSee('href="'.route('password.edit').'"', false);
});
