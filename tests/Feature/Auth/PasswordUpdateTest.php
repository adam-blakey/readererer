<?php

use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\NotPwnedVerifier;

test('password can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->put('/password', [
            'current_password' => 'password',
            'password' => 'a-new-Password-123',
            'password_confirmation' => 'a-new-Password-123',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertTrue(Hash::check('a-new-Password-123', $user->refresh()->password));
});

test('the current password is required and must be right', function (?string $current) {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('password.edit'))
        ->put('/password', [
            'current_password' => $current,
            'password' => 'a-new-Password-123',
            'password_confirmation' => 'a-new-Password-123',
        ])
        ->assertSessionHasErrors('current_password');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
})->with([null, 'wrong-password']);

test('a user who must change their password does not need the current one', function () {
    $user = User::factory()->create(['must_change_password' => true]);

    $this->actingAs($user)
        ->get(route('password.edit'))
        ->assertDontSee('name="current_password"', false);

    $this->put('/password', [
        'password' => 'a-new-Password-123',
        'password_confirmation' => 'a-new-Password-123',
    ])->assertSessionHasNoErrors();

    expect(Hash::check('a-new-Password-123', $user->refresh()->password))->toBeTrue();
});

test('the new password must differ from the current one', function () {
    $user = User::factory()->create(['password' => 'a-new-Password-123']);

    $this->actingAs($user)
        ->from(route('password.edit'))
        ->put('/password', [
            'current_password' => 'a-new-Password-123',
            'password' => 'a-new-Password-123',
            'password_confirmation' => 'a-new-Password-123',
        ])
        ->assertSessionHasErrors('password');
});

test('the new password must have at least 12 characters', function () {
    $this->actingAs(User::factory()->create())
        ->from(route('password.edit'))
        ->put('/password', [
            'current_password' => 'password',
            'password' => 'a-Password1',
            'password_confirmation' => 'a-Password1',
        ])
        ->assertSessionHasErrors('password');
});

test('a password found in a data breach is refused, checked by its hash prefix only', function () {
    $hash = strtoupper(sha1('a-new-Password-123'));
    $http = new Factory;
    $http->fake(['api.pwnedpasswords.com/range/'.substr($hash, 0, 5) => $http->response(substr($hash, 5).':3')]);
    app()->instance(UncompromisedVerifier::class, new NotPwnedVerifier($http));

    $this->actingAs(User::factory()->create())
        ->from(route('password.edit'))
        ->put('/password', [
            'current_password' => 'password',
            'password' => 'a-new-Password-123',
            'password_confirmation' => 'a-new-Password-123',
        ])
        ->assertSessionHasErrors('password');

    $http->assertSent(fn ($request) => $request->url() === 'https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5));
});

test('a password is accepted when the breach check cannot be reached', function () {
    $http = new Factory;
    $http->fake(['api.pwnedpasswords.com/*' => $http->failedConnection()]);
    app()->instance(UncompromisedVerifier::class, new NotPwnedVerifier($http));

    $this->actingAs(User::factory()->create())
        ->from(route('password.edit'))
        ->put('/password', [
            'current_password' => 'password',
            'password' => 'a-new-Password-123',
            'password_confirmation' => 'a-new-Password-123',
        ])
        ->assertSessionHasNoErrors();
});

test('the change password page asks for the current password, links to a reset link and is linked from the user menu', function () {
    $this->actingAs(make_user())
        ->get(route('password.edit'))
        ->assertOk()
        ->assertSee('name="current_password"', false)
        ->assertSee('href="'.route('password.request').'"', false)
        ->assertSee('href="'.route('password.edit').'"', false);
});

test('a user with no email address is told to ask an admin', function () {
    $this->actingAs(make_user(attributes: ['email' => null]))
        ->get(route('password.edit'))
        ->assertSee(__('Forgotten it? Ask an admin to set a new one.'))
        ->assertDontSee('href="'.route('password.request').'"', false);
});
