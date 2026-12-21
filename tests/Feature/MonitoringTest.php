<?php

use App\Enums\UserRole;
use App\Logging\NightwatchFailure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Nightwatch\Facades\Nightwatch;
use Laravel\Pulse\Facades\Pulse;

beforeEach(function () {
    Pulse::startRecording();
});

test('only admins can see the monitoring page', function (UserRole $role, int $status) {
    $this->actingAs(make_user($role))
        ->get(route('settings.monitoring'))
        ->assertStatus($status);
})->with([
    'moderator' => [UserRole::Moderator, 403],
    'admin' => [UserRole::Admin, 200],
]);

test('a guest is sent to log in', function () {
    $this->get(route('settings.monitoring'))->assertRedirect();
});

test('the page explains that the health check has not run', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('settings.monitoring'))
        ->assertOk()
        ->assertSee('The health check has not run yet.')
        ->assertSee('No exceptions in this period.');
});

test('the page shows what Pulse recorded', function () {
    $user = make_user(UserRole::Admin, ['first_name' => 'Alex', 'last_name' => 'Admin']);

    Pulse::record('exception', json_encode(['App\Exceptions\BrokenThing', 'app/Broken.php:12']), now()->timestamp)->max()->count();
    Pulse::record('slow_query', json_encode(['select * from "terms"', 'app/Http/Controllers/TermController.php:20']), 1500)->max()->count();
    Pulse::record('user_request', (string) $user->id)->count();
    Pulse::record('health_check', 'up', 120)->count()->avg();
    Pulse::record('health_check', 'down', 80)->count()->avg();
    Pulse::set('health_check', 'latest', json_encode(['status' => 'down', 'duration' => 80, 'error' => 'HTTP 503']));
    Pulse::set('health_check_failure', (string) now()->timestamp, json_encode(['duration' => 80, 'error' => 'HTTP 503']));
    Pulse::record('cache_hit', 'settings')->count();
    Pulse::record('cache_hit', 'settings')->count();
    Pulse::record('cache_hit', 'settings')->count();
    Pulse::record('cache_miss', 'settings')->count();
    Pulse::ingest();

    $this->actingAs($user)
        ->get(route('settings.monitoring', ['period' => '1_hour']))
        ->assertOk()
        ->assertSee('App\Exceptions\BrokenThing')
        ->assertSee('select * from &quot;terms&quot;', false)
        ->assertSee('1,500 ms')
        ->assertSee('Alex Admin')
        ->assertSee('50%')
        ->assertSee('120 ms')
        ->assertSee('HTTP 503')
        ->assertSee('75%')
        ->assertSee('tracking-block bg-yellow', false)
        ->assertDontSee('Check that the scheduler');
});

test('the page shows whether OPcache is caching compiled code', function () {
    $enabled = function_exists('opcache_get_status') && ((opcache_get_status(false) ?: [])['opcache_enabled'] ?? false);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('settings.monitoring'))
        ->assertOk()
        ->assertSee('OPcache')
        ->{$enabled ? 'assertSee' : 'assertDontSee'}('Cached files')
        ->{$enabled ? 'assertDontSee' : 'assertSee'}('OPcache is off for web requests', false);
});

test('the page warns when the health check has stopped running', function () {
    Pulse::set('health_check', 'latest', json_encode(['status' => 'up', 'duration' => 90, 'error' => null]), now()->subHour());
    Pulse::ingest();

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('settings.monitoring'))
        ->assertOk()
        ->assertSee('Check that the scheduler', false);
});

test('the health check command records the site as up', function () {
    Http::fake([route('health') => Http::response(['status' => 'ok'])]);

    $this->artisan('health:check')->assertSuccessful();
    Pulse::ingest();

    expect(json_decode(Pulse::values('health_check', ['latest'])->first()->value, true))
        ->toMatchArray(['status' => 'up', 'error' => null, 'http_status' => 200]);
});

test('the health check command counts a redirect as down', function () {
    Http::fake([route('health') => Http::response('', 302)]);
    Log::spy();

    $this->artisan('health:check')->assertSuccessful();
    Pulse::ingest();

    Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $context['error'] === 'HTTP 302');
    expect(json_decode(Pulse::values('health_check', ['latest'])->first()->value, true))
        ->toMatchArray(['status' => 'down', 'error' => 'HTTP 302', 'http_status' => 302]);
});

test('the health check command logs a failure', function () {
    Http::fake([route('health') => Http::response(['status' => 'error'], 503)]);
    Log::spy();

    $this->artisan('health:check')->assertSuccessful();
    Pulse::ingest();

    expect(Pulse::values('health_check_failure'))->toHaveCount(1);
    Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $context['error'] === 'HTTP 503' && $context['http_status'] === 503);
    expect(json_decode(Pulse::values('health_check', ['latest'])->first()->value, true))
        ->toMatchArray(['status' => 'down', 'error' => 'HTTP 503', 'http_status' => 503]);
});

test('the health check command sends the Cloudflare Access service token', function () {
    config(['services.cloudflare_access.client_id' => 'id', 'services.cloudflare_access.client_secret' => 'secret']);
    Http::fake();

    $this->artisan('health:check')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->hasHeader('CF-Access-Client-Id', 'id') && $request->hasHeader('CF-Access-Client-Secret', 'secret'));
});

test('the application log shows the newest entries and filters by level', function () {
    $storage = sys_get_temp_dir().'/readererer-logs-'.uniqid();
    mkdir($storage.'/logs', recursive: true);
    app()->useStoragePath($storage);
    file_put_contents($storage.'/logs/laravel-2026-11-08.log', implode("\n", [
        json_encode(['message' => 'Reminder skipped', 'context' => ['term_date_id' => 4], 'level_name' => 'INFO', 'datetime' => '2026-11-08T09:00:00+00:00', 'extra' => []]),
        '[2026-11-08 09:05:00] production.ERROR: Old style failure',
        '#0 app/Broken.php(12): explode()',
        '',
    ]));

    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)
        ->get(route('settings.monitoring.logs'))
        ->assertOk()
        ->assertSeeInOrder(['Old style failure', '#0 app/Broken.php(12)', 'Reminder skipped', '&quot;term_date_id&quot;: 4'], false);

    $this->actingAs($admin)
        ->get(route('settings.monitoring.logs', ['level' => 'error']))
        ->assertOk()
        ->assertSee('Old style failure')
        ->assertDontSee('Reminder skipped');

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('settings.monitoring.logs'))
        ->assertForbidden();
});

test('a failure sending metrics is logged once and shown on the page', function () {
    Cache::flush();
    Log::shouldReceive('channel')->with('daily')->once()->andReturnSelf();
    Log::shouldReceive('warning')->once()->with('Sending metrics to Nightwatch failed', Mockery::on(
        fn (array $context) => $context['reason'] === 'Connection refused for [email]'
    ));

    Nightwatch::unrecoverableExceptionOccurred(new RuntimeException('Connection refused for jo@example.com'));
    Nightwatch::unrecoverableExceptionOccurred(new RuntimeException('Connection refused again'));

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('settings.monitoring'))
        ->assertOk()
        ->assertSee('Sending metrics to Nightwatch last failed')
        ->assertSee('Connection refused for [email]');

    $this->travel(NightwatchFailure::SHOW_MINUTES + 1)->minutes();

    $this->get(route('settings.monitoring'))
        ->assertOk()
        ->assertDontSee('Sending metrics to Nightwatch last failed');
});

test('the page warns when analytics is on without a Nightwatch token', function (?string $token, bool $warned) {
    config(['app.readererer_analytics' => true, 'nightwatch.token' => $token]);

    $response = $this->actingAs(make_user(UserRole::Admin))->get(route('settings.monitoring'))->assertOk();

    $warned ? $response->assertSee('no Nightwatch token is set') : $response->assertDontSee('no Nightwatch token is set');
})->with([
    'no token' => [null, true],
    'token' => ['abc', false],
]);

test('failed checks are limited to the chosen period', function () {
    Pulse::set('health_check_failure', (string) now()->subHours(3)->timestamp, json_encode(['duration' => 80, 'error' => 'HTTP 502']), now()->subHours(3));
    Pulse::ingest();

    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)
        ->get(route('settings.monitoring', ['period' => '1_hour']))
        ->assertDontSee('HTTP 502')
        ->assertSee('No failed checks in this period.');

    $this->actingAs($admin)
        ->get(route('settings.monitoring', ['period' => '6_hours']))
        ->assertSee('HTTP 502');
});
