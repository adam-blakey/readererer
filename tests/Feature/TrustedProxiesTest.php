<?php

use Illuminate\Support\Facades\Route;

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
