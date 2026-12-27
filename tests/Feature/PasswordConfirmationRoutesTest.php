<?php

use App\Http\Middleware\ConfirmPasswordForSensitiveChanges;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

test('exactly these routes ask for the password to be confirmed', function () {
    $actual = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => collect($route->gatherMiddleware())->contains(fn ($middleware) => is_string($middleware) && Str::before($middleware, ':') === ConfirmPasswordForSensitiveChanges::class))
        ->flatMap(fn (RoutingRoute $route) => collect($route->methods())
            ->reject(fn (string $method) => $method === 'HEAD')
            ->map(fn (string $method) => "$method {$route->getName()}"))
        ->sort()
        ->values()
        ->all();

    $expected = collect([
        'PUT ensembles.login.update',
        'GET feature-flags.edit',
        'PUT feature-flags.update',
        'GET settings.edit',
        'PUT settings.update',
        'DELETE settings.reset',
        'GET settings.import',
        'POST settings.import.store',
        'GET settings.membermojo',
        'POST settings.membermojo.store',
        'PUT settings.membermojo.update',
        'POST settings.membermojo.sync',
        'POST settings.membermojo.preview',
        'POST settings.membermojo.verify',
        'POST settings.membermojo.link',
        'POST users.store',
        'GET users.edit',
        'PUT users.update',
        'PATCH users.update',
        'DELETE users.destroy',
        'DELETE users.erase',
        'GET users.password.edit',
        'PUT users.password',
        'DELETE users.two-factor.destroy',
    ])->sort()->values()->all();

    expect($actual)->toBe($expected);
});
