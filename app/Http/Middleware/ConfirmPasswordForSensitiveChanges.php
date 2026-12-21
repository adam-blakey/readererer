<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Features\FewerPasswordPrompts;
use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;
use Symfony\Component\HttpFoundation\Response;

class ConfirmPasswordForSensitiveChanges
{
    private const PENDING_SECONDS = 600;

    private const NOT_SECRET = ['_token', 'must_change_password'];

    private const ROUTINE = ['users.store', 'users.update', 'users.destroy', 'settings.membermojo.preview', 'settings.membermojo.sync', 'settings.membermojo.verify'];

    public function __construct(private RequirePassword $requirePassword, private ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        if ($request->isMethodSafe() || ($ability && $request->user()->cannot($ability, array_values($request->route()->parameters()))) || $this->isRoutine($request)) {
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

    private function isRoutine(Request $request): bool
    {
        if (! $request->routeIs(self::ROUTINE) || ! Feature::active(FewerPasswordPrompts::class)) {
            return false;
        }

        $user = $request->route('user');
        $role = $request->filled('role') ? (int) $request->input('role') : null;

        if (! $user instanceof User) {
            return ($role ?? 0) <= UserRole::Member->value;
        }

        return ($role === null || $role === $user->role->value)
            && (! $request->has('email') || strcasecmp((string) $request->input('email'), (string) $user->email) === 0);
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
