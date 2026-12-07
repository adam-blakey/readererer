<?php

use App\Enums\UserRole;
use App\Features\LoginWithEmail;
use App\Models\User;
use Laravel\Pennant\Feature;

function enableLoginWithEmail(bool $enabled = true): void
{
    config(['app.readererer_feature_flags' => [LoginWithEmail::class => ['enabled' => $enabled]]]);
    Feature::flushCache();
}

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
});

test('login screen tabs the forgotten password link last, after login with Google', function () {
    config(['app.readererer_google_login' => true, 'services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);

    $response = $this->get('/login');

    $response->assertStatus(200);

    // Still reachable by keyboard, but numbered after every other focusable element.
    $response->assertSeeInOrder([
        'href="'.route('password.request').'"',
        'tabindex="7"',
        'I forgot password',
    ], false);
    $response->assertDontSee('tabindex="9999"', false);

    // A positive tabindex is traversed before natural order, so every other element needs one too.
    $response->assertSee('name="username"', false);
    $response->assertSeeInOrder(['name="username"', 'tabindex="2"'], false);
    $response->assertSeeInOrder(['name="password"', 'tabindex="3"'], false);
    $response->assertSeeInOrder(['name="remember_me"', 'tabindex="4"'], false);
    $response->assertSeeInOrder(['tabindex="5"', 'Login'], false);
    $response->assertSeeInOrder(['tabindex="6"', 'Login with Google'], false);
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post('/login', [
        'username' => $user->username,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('ticking remember me keeps the user logged in on this device', function (bool $remember) {
    $user = User::factory()->create();

    $response = $this->post('/login', array_filter([
        'username' => $user->username,
        'password' => 'password',
        'remember_me' => $remember ? 'on' : null,
    ]));

    $recaller = auth()->guard()->getRecallerName();
    $remember ? $response->assertCookie($recaller) : $response->assertCookieMissing($recaller);
})->with(['ticked' => true, 'unticked' => false]);

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'username' => $user->username,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can log in with their email address, ignoring its case, while the flag is on', function () {
    enableLoginWithEmail();
    $user = User::factory()->create(['email' => 'Jo.Bloggs@example.com']);

    $this->get('/login')->assertSee('Username or email');
    $this->post('/login', ['username' => 'jo.bloggs@EXAMPLE.com', 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
});

test('an email address does not log in while the flag is off', function () {
    enableLoginWithEmail(false);
    $user = User::factory()->create();

    $this->get('/login')->assertDontSee('Username or email');
    $this->post('/login', ['username' => $user->email, 'password' => 'password']);

    $this->assertGuest();
});

test('an email address does not log in with the wrong password, a shared login or an address used twice', function (string $case) {
    enableLoginWithEmail();
    $user = User::factory()->create(['email' => 'shared@example.com', 'role' => $case === 'shared login' ? UserRole::Ensemble : UserRole::Member]);
    if ($case === 'address used twice') {
        User::factory()->create(['email' => 'SHARED@example.com']);
    }

    $this->post('/login', ['username' => $user->email, 'password' => $case === 'wrong password' ? 'wrong-password' : 'password']);

    $this->assertGuest();
})->with(['wrong password', 'shared login', 'address used twice']);

test('a username still logs in while the flag is on', function () {
    enableLoginWithEmail();
    $user = User::factory()->create();

    $this->post('/login', ['username' => $user->username, 'password' => 'password']);

    $this->assertAuthenticatedAs($user);
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});

test('there is no public sign-up page', function () {
    $this->get('/register')->assertNotFound();
    $this->post('/register', ['email' => 'new@example.com'])->assertNotFound();
});

test('failed logins against one account from many addresses lock it, whether the username or the email was typed', function () {
    enableLoginWithEmail();
    $user = make_user(attributes: ['email' => 'member@example.com']);

    foreach (range(1, 50) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.'.intdiv($i, 250).'.'.$i])
            ->post('/login', ['username' => $i % 2 ? $user->username : 'member@example.com', 'password' => 'wrong']);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
        ->post('/login', ['username' => 'member@example.com', 'password' => 'password'])
        ->assertSessionHasErrors('username');
    $this->assertGuest();

    $other = make_user();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])
        ->post('/login', ['username' => $other->username, 'password' => 'password']);
    $this->assertAuthenticatedAs($other);
});
