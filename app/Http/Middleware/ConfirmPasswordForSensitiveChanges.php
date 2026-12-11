<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ConfirmPasswordForSensitiveChanges
{
    private const PENDING_SECONDS = 600;

    private const NOT_SECRET = ['_token', 'must_change_password'];

    public function __construct(private RequirePassword $requirePassword, private ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        if ($request->isMethodSafe() || ($ability && $request->user()->cannot($ability, array_values($request->route()->parameters())))) {
            return $next($request);
        }

        if ($request->has('confirm_password')) {
            return $this->throttle->handle($request, fn (Request $request) => $this->confirmAndReplay($request, $next), 6, 1, 'password.confirm');
        }

        $response = $this->requirePassword->handle($request, $next);

        if ($response->isRedirect(route('password.confirm'))) {
            $secrets = array_diff(preg_grep('/password|secret|token/i', array_keys($request->post())), self::NOT_SECRET);
            $request->session()->put('password_confirm', [
                'input' => Arr::except($request->post(), $secrets),
                // Files and secrets are not kept, so a form with one is refilled for another submit instead of saved.
                'url' => $request->allFiles() || array_filter(Arr::only($request->post(), $secrets), 'filled') ? null : $request->fullUrl(),
                'method' => $request->method(),
                'previous' => url()->previous(),
                'at' => now()->getTimestamp(),
            ]);
        }

        return $response;
    }

    private function confirmAndReplay(Request $request, Closure $next): Response
    {
        $pending = $request->session()->get('password_confirm', []);

        if (($pending['url'] ?? null) !== $request->fullUrl() || $pending['method'] !== $request->method() || ($pending['at'] ?? 0) < now()->getTimestamp() - self::PENDING_SECONDS) {
            $request->session()->forget('password_confirm');

            return redirect()->route('password.confirm');
        }

        if (! Auth::guard('web')->getProvider()->validateCredentials($request->user(), ['password' => $request->confirm_password])) {
            Log::warning('Password confirmation failed');

            return redirect()->route('password.confirm')->withErrors(['password' => __('auth.password')]);
        }

        $request->session()->forget('password_confirm');
        $request->session()->put('auth.password_confirmed_at', time());
        $request->replace($pending['input']);
        $request->headers->set('referer', $pending['previous']);

        return $next($request);
    }
}
