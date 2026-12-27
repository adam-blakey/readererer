<?php

use App\Enums\UserRole;
use App\Http\Controllers\SettingController;
use App\Support\SystemChecks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;

test('admins see the health and security checks on the settings page', function () {
    config(['app.debug' => true]);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('settings.edit'))
        ->assertOk()
        ->assertSee('Health and security checks')
        ->assertSee('The PHP curl extension is installed')
        ->assertSee('allow_url_include is off')
        ->assertSee('Set APP_DEBUG=false');
});

test('a passing check hides its fix', function () {
    config(['app.debug' => false]);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('settings.edit'))
        ->assertSee('Debug mode is off')
        ->assertDontSee('Set APP_DEBUG=false');
});

test('moderators do not see the checks', function () {
    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('settings.edit'))
        ->assertOk()
        ->assertDontSee('Health and security checks');
});

test('the scheduler check shows when it last ran and fails after five missed minutes', function () {
    $scheduler = fn () => collect(SystemChecks::all())->first(fn ($check) => str_starts_with($check[0], 'The scheduler'));

    Cache::forget(SystemChecks::SCHEDULER_HEARTBEAT);
    expect($scheduler())->sequence('The scheduler has not run yet', false, fn ($fix) => $fix->toContain('schedule:run'));

    $this->travelTo(Carbon::parse('2026-12-07 14:05', config('app.timezone')));
    Artisan::call('schedule:test', ['--name' => 'scheduler-heartbeat']);
    expect($scheduler()[0])->toBe('The scheduler last ran 7 December 2026, 14:05')
        ->and($scheduler()[1])->toBeTrue();

    $this->travel(5)->minutes();
    expect($scheduler()[1])->toBeTrue();

    $this->travel(1)->minutes();
    expect($scheduler()[1])->toBeFalse();
});

test('the encryption scan check shows its last run, reports a find for seven days and fails once 26 hours old', function () {
    $scan = fn () => collect(SystemChecks::all())->first(fn ($check) => str_starts_with($check[0], 'The scan for unencrypted'));

    Cache::forget(SystemChecks::ENCRYPTION_SCAN);
    Cache::forget(SystemChecks::ENCRYPTION_SCAN_FOUND);
    expect($scan())->sequence('The scan for unencrypted personal data has not run yet', false, fn ($fix) => $fix->toContain('application log'));

    $this->travelTo(Carbon::parse('2026-12-07 14:00', config('app.timezone')));
    $this->artisan('data:encrypt');
    expect($scan())->toBe(['The scan for unencrypted personal data last ran 7 December 2026, 14:00 and found none', true, '']);

    $this->travel(25)->hours();
    expect($scan()[1])->toBeTrue();

    $this->travel(61)->minutes();
    expect($scan())->toMatchArray(['The scan for unencrypted personal data last ran 7 December 2026, 14:00', false]);

    $user = make_user();
    DB::table('users')->where('id', $user->id)->update(['phone_number' => '07700 900123']);
    $this->artisan('data:encrypt');
    $this->travel(1)->hours();
    $this->artisan('data:encrypt');
    expect($scan())->toMatchArray(['The scan for unencrypted personal data found some on 8 December 2026, 16:01, in users.phone_number', false]);

    $this->travel(7)->days();
    $this->artisan('data:encrypt');
    expect($scan()[1])->toBeTrue();
});

test('the Redis check shows how Redis is reached, only while the site uses Redis', function (array $redis, string $label, bool $passed) {
    $check = fn () => collect(SystemChecks::all())->first(fn ($check) => str_contains($check[0], 'Redis'));

    config(['database.redis.default' => $redis + ['port' => 6379]]);
    expect($check())->toBeNull();

    config(['queue.default' => 'redis']);
    expect($check())->toMatchArray([$label, $passed]);
})->with([
    'socket' => [['host' => '/var/run/redis.sock'], 'Redis connects through a Unix socket', true],
    'unix scheme' => [['scheme' => 'unix', 'path' => '/var/run/redis.sock', 'host' => null], 'Redis connects through a Unix socket', true],
    'loopback' => [['host' => '127.0.0.1'], 'Redis connects over TCP to this server (127.0.0.1:6379)', true],
    'another host' => [['host' => 'redis.example.com'], 'Redis connects over TCP to redis.example.com:6379', false],
    'url' => [['url' => 'tcp://redis.example.com:6380', 'host' => null], 'Redis connects over TCP to redis.example.com:6380', false],
]);

test('a SQLite database passes the database check', function () {
    config(['database.default' => 'sqlite']);

    expect(collect(SystemChecks::all())->firstWhere(0, 'The database is a SQLite file on this server'))->not->toBeNull();
});

test('the deployment check shows the release number and when it was deployed', function () {
    $release = sys_get_temp_dir().'/readererer-'.uniqid().'/releases/42';
    mkdir($release, recursive: true);
    file_put_contents($release.'/VERSION', 'v1.2.3');
    touch($release.'/VERSION', mktime(14, 5, 0, 12, 7, 2026));
    config(['app.timezone' => date_default_timezone_get(), 'app.readererer_twenty_four_hour_clock' => true]);

    expect(SystemChecks::deploymentCheck($release))->toBe(['Deployment 42, deployed 7 December 2026, 14:05', true, ''])
        ->and(SystemChecks::deploymentCheck(dirname($release, 2)))->toBeNull();

    rename($release, dirname($release, 2).'/site');
    expect(SystemChecks::deploymentCheck(dirname($release, 2).'/site')[0])->toBe('Last deployed 7 December 2026, 14:05');
});

test('the checks sit above the settings while one fails and below them once all pass', function (bool $passed, array $order) {
    $this->actingAs(make_user(UserRole::Admin));

    $this->view('settings.edit', [
        'page_name' => 'Settings',
        'has_uploaded_logo' => false,
        'has_uploaded_logo_dark' => false,
        'has_uploaded_favicon' => false,
        'has_google_client_secret' => false,
        'latest_backup' => null,
        'checks' => [['Debug mode is off', $passed, 'Set APP_DEBUG=false']],
        'switch_groups' => SettingController::switchGroups(),
        'errors' => new ViewErrorBag,
    ])->assertSeeInOrder($order);
})->with([
    'a check fails' => [false, ['Health and security checks', 'Save settings']],
    'all checks pass' => [true, ['Save settings', 'Health and security checks']],
]);

test('the backup check appears only while backups are on and passes once an archive password is set', function () {
    $check = fn () => collect(SystemChecks::all())->firstWhere(0, 'Backups are encrypted');

    config(['app.readererer_backups' => false]);
    expect($check())->toBeNull();

    config(['app.readererer_backups' => true, 'backup.backup.password' => null]);
    expect($check()[1])->toBeFalse();

    config(['backup.backup.password' => 'secret']);
    expect($check()[1])->toBeTrue();
});
