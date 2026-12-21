<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class ConfirmPasswordForSensitiveChanges
{
    private const PENDING_SECONDS = 600;

    private const NOT_SECRET = ['_token', 'must_change_password'];

    private const FILES_FOLDER = 'password-confirm';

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
            $this->forgetPending($request);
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

    private function confirmAndReplay(Request $request, Closure $next): Response
    {
        $pending = $request->session()->get('password_confirm', []);

        if (($pending['url'] ?? null) !== $request->fullUrl() || $pending['method'] !== $request->method() || ($pending['at'] ?? 0) < now()->getTimestamp() - self::PENDING_SECONDS) {
            $this->forgetPending($request);

            return redirect()->route('password.confirm');
        }

        if (! Auth::guard('web')->getProvider()->validateCredentials($request->user(), ['password' => $request->confirm_password])) {
            Log::warning('Password confirmation failed');

            return redirect()->route('password.confirm')->withErrors(['password' => __('auth.password')]);
        }

        $request->session()->forget('password_confirm');
        $request->session()->put('auth.password_confirmed_at', time());
        $request->replace($pending['input']);
        $request->files->replace(Arr::undot(Arr::map($pending['files'] ?? [], fn (array $file) => new UploadedFile(Storage::disk('local')->path($file['path']), $file['name'], $file['type'], test: true))));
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
        $disk = Storage::disk('local');
        $disk->delete(array_filter($disk->files(self::FILES_FOLDER), fn (string $path) => $disk->lastModified($path) < now()->getTimestamp() - self::PENDING_SECONDS));

        return Arr::map(array_filter(Arr::dot($request->allFiles()), fn (UploadedFile $file) => $file->isValid()), fn (UploadedFile $file) => [
            'path' => $file->store(self::FILES_FOLDER, 'local'),
            'name' => $file->getClientOriginalName(),
            'type' => $file->getClientMimeType(),
        ]);
    }

    private function forgetPending(Request $request): void
    {
        Storage::disk('local')->delete(array_column($request->session()->pull('password_confirm.files', []), 'path'));
        $request->session()->forget('password_confirm');
    }
}
