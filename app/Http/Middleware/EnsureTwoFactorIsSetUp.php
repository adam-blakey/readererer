<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactorIsSetUp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.readererer_two_factor') !== 'enforce' || ! $request->user() || $request->user()->hasTwoFactor() || $request->user()->cannot('useTwoFactor', User::class) || $request->routeIs('two-factor.edit', 'two-factor.store', 'password.edit', 'password.update', 'password.request', 'password.email', 'password.reset', 'password.store', 'logout')) {
            return $next($request);
        }

        abort_if($request->expectsJson(), Response::HTTP_FORBIDDEN, __('You must turn on two-factor authentication before continuing.'));

        return redirect()->guest(route('two-factor.edit'));
    }
}
