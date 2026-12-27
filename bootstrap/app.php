<?php

use App\Http\Middleware\AddLogContext;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\CombineDateTimeInputs;
use App\Http\Middleware\ConfirmPasswordForSensitiveChanges;
use App\Http\Middleware\EnsurePasswordIsChanged;
use App\Http\Middleware\EnsureTwoFactorIsSetUp;
use App\Http\Middleware\EnsureTwoFactorIsVerified;
use App\Http\Middleware\PreventRequestForgery;
use App\Http\Middleware\UnpackTermDates;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as FrameworkPreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->append(AddSecurityHeaders::class);
        $middleware->prepend(UnpackTermDates::class);
        $middleware->trimStrings(except: ['confirm_password']);
        $middleware->web(
            append: [AddLogContext::class, EnsureTwoFactorIsVerified::class, EnsurePasswordIsChanged::class, EnsureTwoFactorIsSetUp::class, CombineDateTimeInputs::class],
            replace: [FrameworkPreventRequestForgery::class => PreventRequestForgery::class],
        );
        $middleware->appendToPriorityList(Authorize::class, ConfirmPasswordForSensitiveChanges::class);
        $middleware->redirectGuestsTo(fn (Request $request) => login_url($request));
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (ValidationException $e) {
            Log::info('Validation failed', ['fields' => array_keys($e->errors())]);
        });
        $exceptions->render(function (HttpExceptionInterface $e) {
            if (in_array($e->getStatusCode(), [403, 419, 429], true)) {
                Log::warning('Request refused', ['status' => $e->getStatusCode()]);
            }
        });
        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            if (! $request->user() && $request->isMethod('GET') && ! $request->expectsJson()) {
                return redirect(login_url($request));
            }
        });
    })->create();
