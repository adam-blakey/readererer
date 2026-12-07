<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

test('each request gets an id and its route in the log context', function () {
    $user = make_user();

    $response = $this->actingAs($user)->get(route('dashboard'));

    expect($response->headers->get('X-Request-Id'))->toBe(Context::get('request_id'))
        ->and(Context::get('route'))->toBe('dashboard')
        ->and(Context::get('uri'))->toBe('dashboard')
        ->and(Context::get('user_id'))->toBe($user->id);
});

test('nightwatch stays off without a token but provides its log channel', function () {
    expect(config('nightwatch.enabled'))->toBeFalse()
        ->and(config('logging.channels.nightwatch.driver'))->toBe('custom');
});

test('the nightwatch agent gets its server from config, so a cached config keeps it', function () {
    config(['nightwatch.base_url' => 'https://watch.test']);

    app()->getProvider(AppServiceProvider::class)->boot();

    expect($_SERVER['NIGHTWATCH_BASE_URL'])->toBe('https://watch.test');

    unset($_SERVER['NIGHTWATCH_BASE_URL']);
});

test('refused requests, failed logins and password confirmations are logged without personal data', function () {
    Log::spy();
    $user = make_user();

    $this->post(route('login'), ['username' => ' Nobody@Example.com ', 'password' => 'wrong']);
    $hash = substr(hash_hmac('sha256', 'nobody@example.com', config('app.key')), 0, 12);
    Log::shouldHaveReceived('warning')->with('Login failed', ['user_id' => null, 'identifier_hash' => $hash]);

    $this->actingAs($user)->post(route('password.confirm'), ['password' => 'wrong']);
    Log::shouldHaveReceived('warning')->with('Password confirmation failed')->once();

    $this->actingAs($user)->put(route('settings.update'), []);
    Log::shouldHaveReceived('warning')->with('Request refused', ['status' => 403]);
});

test('two-factor recovery code use, challenge success and failed disable are logged', function () {
    Log::spy();
    $user = make_user();
    $user->forceFill(['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'two_factor_recovery_codes' => ['abcde-12345']])->save();

    $this->actingAs($user)->withSession(['two_factor.pending' => true])
        ->post(route('two-factor.verify'), ['code' => 'abcde-12345']);
    Log::shouldHaveReceived('notice')->with('Two-factor recovery code used', ['user_id' => $user->id, 'remaining' => 0]);
    Log::shouldHaveReceived('info')->with('Two-factor challenge passed', ['user_id' => $user->id]);

    $this->actingAs($user)->delete(route('two-factor.destroy'), ['code' => 'nope']);
    Log::shouldHaveReceived('warning')->with('Two-factor code was incorrect when turning it off', ['user_id' => $user->id]);
});
