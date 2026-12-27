<?php

use App\Enums\UserRole;
use App\Models\User;
use PragmaRX\Google2FA\Google2FA;

function current_code(string $secret): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

function make_two_factor_user(UserRole $role = UserRole::Member): User
{
    return make_user($role, [
        'two_factor_secret' => app(Google2FA::class)->generateSecretKey(32),
        'two_factor_recovery_codes' => ['aaaaa-bbbbb', 'ccccc-ddddd'],
    ]);
}

test('a member turns on two-factor authentication with a code from their app', function () {
    $user = make_user();

    $this->actingAs($user)->get(route('two-factor.edit'))->assertOk()->assertSee('<svg', false);
    $secret = session('two_factor.setup_secret');

    $this->post(route('two-factor.store'), ['password' => 'password', 'code' => '000000'])->assertSessionHasErrors('code');
    expect($user->fresh()->hasTwoFactor())->toBeFalse();

    $this->post(route('two-factor.store'), ['password' => 'password', 'code' => current_code($secret)])
        ->assertRedirect(route('two-factor.edit'));

    $user->refresh();
    expect($user->two_factor_secret)->toBe($secret)
        ->and($user->two_factor_recovery_codes)->toHaveCount(8)
        ->and($user->getRawOriginal('two_factor_secret'))->not->toBe($secret);

    $this->get(route('two-factor.edit'))->assertSee($user->two_factor_recovery_codes[0]);
});

test('shared ensemble logins cannot use two-factor authentication', function () {
    $this->actingAs(make_user(UserRole::Ensemble))->get(route('two-factor.edit'))->assertForbidden();
});

test('logging in asks for a code before any other page', function () {
    $user = make_two_factor_user();

    $this->post('/login', ['username' => $user->username, 'password' => 'password']);
    $this->assertAuthenticatedAs($user);

    $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
    $this->get(route('users.show', $user))->assertRedirect(route('two-factor.challenge'));
    $this->get(route('two-factor.challenge'))->assertOk();

    $this->post(route('two-factor.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
    $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));

    $this->post(route('two-factor.verify'), ['code' => current_code($user->two_factor_secret)])
        ->assertRedirect(route('dashboard', absolute: false));
    $this->get(route('dashboard'))->assertOk();
});

test('the web manifest the challenge page loads does not become the page after logging in', function () {
    $user = make_two_factor_user();

    $this->post('/login', ['username' => $user->username, 'password' => 'password']);
    $this->get(route('dashboard'));
    $this->get(route('manifest'))->assertOk();

    $this->post(route('two-factor.verify'), ['code' => current_code($user->two_factor_secret)])
        ->assertRedirect(route('dashboard'));
});

test('a recovery code logs in once', function () {
    $user = make_two_factor_user();

    $this->post('/login', ['username' => $user->username, 'password' => 'password']);
    $this->post(route('two-factor.verify'), ['code' => 'AAAAA-BBBBB'])->assertSessionHasNoErrors();
    expect($user->fresh()->two_factor_recovery_codes)->toBe(['ccccc-ddddd']);

    $this->post('/logout');
    $this->post('/login', ['username' => $user->username, 'password' => 'password']);
    $this->post(route('two-factor.verify'), ['code' => 'aaaaa-bbbbb'])->assertSessionHasErrors('code');
});

test('users without two-factor authentication are not asked for a code', function () {
    $user = make_user();

    $this->post('/login', ['username' => $user->username, 'password' => 'password']);

    $this->get(route('dashboard'))->assertOk();
});

test('turning it off needs a code', function () {
    $user = make_two_factor_user();

    $this->actingAs($user)->get(route('two-factor.edit'))->assertOk();
    $this->delete(route('two-factor.destroy'), ['code' => '000000'])->assertSessionHasErrors('code');
    expect($user->fresh()->hasTwoFactor())->toBeTrue();

    $this->delete(route('two-factor.destroy'), ['code' => current_code($user->two_factor_secret)]);
    expect($user->fresh()->hasTwoFactor())->toBeFalse();
});

test('an admin can turn off another user\'s two-factor authentication', function () {
    $user = make_two_factor_user();

    $this->actingAs(make_user(UserRole::Moderator))->delete(route('users.two-factor.destroy', $user))->assertForbidden();
    $this->actingAs(make_user(UserRole::Admin))->delete(route('users.two-factor.destroy', $user))
        ->assertRedirect(route('users.show', $user));

    expect($user->fresh()->hasTwoFactor())->toBeFalse();
});

test('a member waiting on the challenge is let in once an admin turns off their two-factor authentication', function (string $method, string $route) {
    $user = make_two_factor_user();

    $this->post('/login', ['username' => $user->username, 'password' => 'password']);
    $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));

    $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null])->save();
    auth()->forgetGuards();

    $response = $this->call($method, route($route), ['code' => '123456']);
    $route === 'dashboard' ? $response->assertOk() : $response->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertOk();
})->with([
    'opening another page' => ['GET', 'dashboard'],
    'reloading the challenge' => ['GET', 'two-factor.challenge'],
    'posting a code' => ['POST', 'two-factor.verify'],
]);

test('a code is refused, not an error, once two-factor authentication is off', function () {
    $this->actingAs(make_user())->delete(route('two-factor.destroy'), ['code' => '123456'])->assertSessionHasErrors('code');
});

test('an authenticator code cannot be used twice', function () {
    $user = make_two_factor_user();
    $code = current_code($user->two_factor_secret);

    expect($user->verifyTwoFactorCode($code))->toBeTrue()
        ->and($user->fresh()->verifyTwoFactorCode($code))->toBeFalse();
});

test('the code used to turn on two-factor authentication cannot be replayed at login', function () {
    $user = make_user();

    $this->actingAs($user)->get(route('two-factor.edit'));
    $secret = session('two_factor.setup_secret');
    $code = current_code($secret);
    $this->post(route('two-factor.store'), ['password' => 'password', 'code' => $code]);

    expect($user->fresh()->verifyTwoFactorCode($code))->toBeFalse();
});

test('too many wrong two-factor codes in an hour refuse even a correct code', function () {
    $user = make_two_factor_user();

    $google2fa = app(Google2FA::class);
    $timestep = $google2fa->getTimestamp();
    $valid = collect(range(-3, 3))->map(fn ($offset) => $google2fa->oathTotp($user->two_factor_secret, $timestep + $offset));
    $wrong = collect(range(0, 30))->map(fn ($i) => str_pad((string) $i, 6, '0', STR_PAD_LEFT))->reject(fn ($code) => $valid->contains($code))->take(20);

    expect($wrong)->toHaveCount(20);

    foreach ($wrong as $code) {
        expect($user->verifyTwoFactorCode($code))->toBeFalse();
    }

    expect($user->verifyTwoFactorCode(current_code($user->two_factor_secret)))->toBeFalse();
});

test('requiring two-factor sends members without it to set it up first', function () {
    config(['app.readererer_two_factor' => 'enforce']);
    $user = make_user();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('two-factor.edit'));
    $this->getJson(route('users.show', $user))->assertForbidden();
    $this->get(route('two-factor.edit'))->assertOk()->assertSee(__('This site requires two-factor authentication. Turn it on to continue.'));

    $this->post(route('two-factor.store'), ['password' => 'password', 'code' => current_code(session('two_factor.setup_secret'))]);
    $this->get(route('dashboard'))->assertOk();
});

test('requiring two-factor lets shared ensemble logins and users with it through', function () {
    config(['app.readererer_two_factor' => 'enforce']);

    $this->actingAs(make_two_factor_user())->get(route('users.index'))->assertForbidden();
    expect($this->actingAs(make_user(UserRole::Ensemble))->get(route('dashboard'))->isRedirect())->toBeFalse();
});

test('encouraging two-factor shows a dashboard notice only to members without it', function (string $setting, bool $shown) {
    config(['app.readererer_two_factor' => $setting]);

    $this->actingAs(make_user())->get(route('dashboard'))->assertOk()
        ->{$shown ? 'assertSee' : 'assertDontSee'}(__('Turn on two-factor authentication'));
    $this->actingAs(make_two_factor_user())->withSession(['two_factor.pending' => false])->get(route('dashboard'))
        ->assertDontSee(__('Turn on two-factor authentication'));
})->with([['encourage', true], ['off', false]]);

test('the users list and user page show who has two-factor on', function () {
    $admin = make_user(UserRole::Admin);
    $on = make_two_factor_user();

    $this->actingAs($admin)->get(route('users.index'))->assertOk()->assertSee(__('Two factor enabled'));
    $this->get(route('users.show', $on))->assertOk()->assertSeeInOrder([__('Two-factor authentication'), __('On')]);
    $this->get(route('users.show', $admin))->assertOk()->assertSeeInOrder([__('Two-factor authentication'), __('Off')]);
});

test('turning on two-factor authentication needs the account password', function (?string $password) {
    $user = make_user();
    $this->actingAs($user)->get(route('two-factor.edit'))->assertSee('name="password"', false);

    $this->post(route('two-factor.store'), ['password' => $password, 'code' => current_code(session('two_factor.setup_secret'))])
        ->assertSessionHasErrors('password');

    expect($user->fresh()->hasTwoFactor())->toBeFalse();
})->with([null, 'wrong-password']);
