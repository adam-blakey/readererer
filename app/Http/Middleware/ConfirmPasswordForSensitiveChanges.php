<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Features\FewerPasswordPrompts;
use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Symfony\Component\HttpFoundation\Response;

class ConfirmPasswordForSensitiveChanges
{
    private const PENDING_SECONDS = 600;

    private const NOT_SECRET = ['_token', 'must_change_password'];

    private const FILES_FOLDER = 'password-confirm';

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
            abort_if($request->allFiles() && ! RateLimiter::attempt('password-confirm-files:'.$request->user()->id, 10, fn () => true), 429);
            self::forgetPending($request);
            $secrets = array_diff(preg_grep('/password|secret|token/i', array_keys($request->post())), self::NOT_SECRET);
            // Secrets are not kept, so a form with a filled one is refilled for another submit instead of saved.
            $replayable = ! array_filter(Arr::only($request->post(), $secrets), 'filled');
            $request->session()->put('password_confirm', [
                'input' => Arr::except($request->post(), $secrets),
                'files' => $replayable ? $this->keepFiles($request) : [],
                'url' => $replayable ? $request->fullUrl() : null,
                'method' => $request->method(),
                'previous' => url()->previous(),
                'at' => now()->getTimestamp(),
            ]);
        }

        return $response;
    }

    private function isRoutine(Request $request): bool
    {
        if ($request->has('confirm_password') || ! $request->routeIs(self::ROUTINE) || ! Feature::active(FewerPasswordPrompts::class)) {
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
            self::forgetPending($request);

            return redirect()->route('password.confirm');
        }

        if (! Auth::guard('web')->getProvider()->validateCredentials($request->user(), ['password' => $request->confirm_password])) {
            Log::warning('Password confirmation failed');

            return redirect()->route('password.confirm')->withErrors(['password' => __('auth.password')]);
        }

        $request->session()->forget('password_confirm');
        $request->session()->put('auth.password_confirmed_at', time());
        $request->replace($pending['input']);
        // A file that failed to upload or has gone is restored as a failed upload, so validation reports it.
        $request->files->replace(Arr::undot(Arr::map($pending['files'] ?? [], fn (array $file) => new UploadedFile(
            Storage::disk('local')->path($file['path']),
            $file['name'],
            $file['type'],
            Storage::disk('local')->exists($file['path']) ? UPLOAD_ERR_OK : UPLOAD_ERR_CANT_WRITE,
            test: true,
        ))));
        (fn () => $this->convertedFiles = null)->call($request);
        $request->headers->set('referer', $pending['previous']);

        try {
            return $next($request);
        } finally {
            Storage::disk('local')->delete(array_column($pending['files'] ?? [], 'path'));
        }
    }

    private function keepFiles(Request $request): array
    {
        return Arr::map(Arr::dot($request->allFiles()), function (UploadedFile $file) {
            $name = Str::random(40);

            if ($file->isValid()) {
                $file->storeAs(self::FILES_FOLDER, $name, 'local');
            }

            return ['path' => self::FILES_FOLDER.'/'.$name, 'name' => $file->getClientOriginalName(), 'type' => $file->getClientMimeType()];
        });
    }

    public static function deleteExpiredFiles(): void
    {
        $disk = Storage::disk('local');
        $disk->delete(array_filter($disk->files(self::FILES_FOLDER), fn (string $path) => $disk->lastModified($path) < now()->getTimestamp() - self::PENDING_SECONDS));
    }

    public static function forgetPending(Request $request): void
    {
        Storage::disk('local')->delete(array_column($request->session()->pull('password_confirm.files', []), 'path'));
        $request->session()->forget('password_confirm');
    }
}
