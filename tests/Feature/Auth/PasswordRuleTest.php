<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\User;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password as PasswordRule;

test('every form that sets a password refuses one of 11 characters', function (Closure $request) {
    $short = 'aB3-defghij';
    expect(strlen($short))->toBe(11);

    $request($this, ['password' => $short, 'password_confirmation' => $short])->assertSessionHasErrors('password');

    $long = $short.'k';
    $request($this, ['password' => $long, 'password_confirmation' => $long])->assertSessionHasNoErrors();
})->with([
    'own change' => fn ($test, $data) => $test->actingAs(User::factory()->create(['password' => 'Old-Password-123']))->put(route('password.update'), $data + ['current_password' => 'Old-Password-123']),
    'reset' => function ($test, $data) {
        $user = User::where('email', 'reset@example.com')->first() ?? User::factory()->create(['email' => 'reset@example.com']);

        return $test->post(route('password.store'), $data + ['token' => Password::createToken($user), 'email' => $user->email]);
    },
    'set by an admin' => fn ($test, $data) => $test->actingAs(make_user(UserRole::Admin))->put(route('users.password', make_user()), $data),
    'shared login' => fn ($test, $data) => $test->actingAs(make_user(UserRole::Admin))->put(route('ensembles.login.update', Ensemble::factory()->create()), $data + ['username' => fake()->unique()->userName()]),
]);

test('user:create checks its temporary password against the password rule', function () {
    PasswordRule::defaults(fn () => PasswordRule::min(17));

    $this->artisan('user:create', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com'])->assertFailed();

    expect(User::where('email', 'ada@example.com')->exists())->toBeFalse();
});

test('existing short passwords still log in', function () {
    $user = User::factory()->create();

    $this->post('/login', ['username' => $user->username, 'password' => 'password'])->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);
    expect(Hash::check('password', $user->password))->toBeTrue();
});

test('the Pwned Passwords check gives up after 5 seconds', function () {
    $verifier = app(UncompromisedVerifier::class);

    expect($verifier)->toBeInstanceOf(NotPwnedVerifier::class)
        ->and((fn () => $this->timeout)->call($verifier))->toBe(5);
});
