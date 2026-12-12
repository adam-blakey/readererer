<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

beforeEach(function () {
    Route::get('/_ip', fn () => request()->ip().'|'.request()->getScheme());
});

test('forwarded client details are believed only from a trusted proxy', function (string $remote, string $expected) {
    config(['trustedproxy.proxies' => ['173.245.48.0/20']]);

    $this->withServerVariables(['REMOTE_ADDR' => $remote])
        ->get('/_ip', ['X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https'])
        ->assertSee($expected, false);
})->with([
    'trusted' => ['173.245.48.1', '203.0.113.9|https'],
    'untrusted' => ['198.51.100.7', '198.51.100.7|http'],
]);

test('no proxy is trusted by default', function () {
    expect(config('trustedproxy.proxies'))->toBe([]);

    $this->withServerVariables(['REMOTE_ADDR' => '173.245.48.1'])
        ->get('/_ip', ['X-Forwarded-For' => '203.0.113.9'])
        ->assertSee('173.245.48.1', false);
});

describe('Cloudflare ranges', function () {
    beforeEach(function () {
        $this->rangesFile = config('trustedproxy.cloudflare_ranges_file');
        @unlink($this->rangesFile);
        config(['trustedproxy.cloudflare' => true]);
    });

    afterEach(function () {
        @unlink($this->rangesFile);
        unset($_SERVER['TRUSTED_PROXIES']);
    });

    function cloudflare_response(array $ipv4, array $ipv6 = ['2400:cb00::/32']): array
    {
        return ['success' => true, 'result' => ['ipv4_cidrs' => $ipv4, 'ipv6_cidrs' => $ipv6]];
    }

    test('are fetched from Cloudflare and replace the bundled list', function () {
        Http::fake(['api.cloudflare.com/*' => Http::response(cloudflare_response(['198.51.100.0/24']))]);

        $this->artisan('cloudflare:refresh-ips')->assertSuccessful();

        $_SERVER['TRUSTED_PROXIES'] = 'cloudflare, 192.0.2.1';
        expect((require config_path('trustedproxy.php'))['proxies'])->toBe(['198.51.100.0/24', '2400:cb00::/32', '192.0.2.1']);
    });

    test('keep the current list when the response is unusable', function (Closure $response) {
        file_put_contents($this->rangesFile, '<?php return '.var_export(['198.51.100.0/24'], true).';');
        Http::fake(['api.cloudflare.com/*' => $response]);

        $this->artisan('cloudflare:refresh-ips')->assertSuccessful();

        expect(require $this->rangesFile)->toBe(['198.51.100.0/24']);
    })->with([
        'server error' => [fn () => Http::response('', 500)],
        'everything' => [fn () => Http::response(cloudflare_response(['0.0.0.0/0']))],
        'not a range' => [fn () => Http::response(cloudflare_response(['198.51.100.0/24; rm -rf']))],
        'empty' => [fn () => Http::response(cloudflare_response([], []))],
    ]);

    test('are not fetched unless TRUSTED_PROXIES asks for Cloudflare', function () {
        config(['trustedproxy.cloudflare' => false]);
        Http::fake();

        $this->artisan('cloudflare:refresh-ips')->assertSuccessful();

        Http::assertNothingSent();
        expect(file_exists($this->rangesFile))->toBeFalse();
    });

    test('fall back to the bundled list until they have been fetched', function () {
        $_SERVER['TRUSTED_PROXIES'] = 'cloudflare';

        expect((require config_path('trustedproxy.php'))['proxies'])->toContain('173.245.48.0/20', '2c0f:f248::/32');
    });

    test('are refreshed whenever the app is optimised', function () {
        expect(ServiceProvider::$optimizeCommands)->toContain('cloudflare:refresh-ips');
    });

    test('are refreshed daily', function () {
        expect(collect(app(Schedule::class)->events())->pluck('command')->implode(' '))->toContain('cloudflare:refresh-ips');
    });
});
