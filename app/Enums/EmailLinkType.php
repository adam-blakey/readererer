<?php

namespace App\Enums;

use App\Features\QueuedEmails;
use App\Models\User;
use App\Notifications\EmailLink;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Throwable;

enum EmailLinkType
{
    case ResetPassword;
    case LoginLink;

    public const string NOT_SENT = 'The email could not be sent. Please try again later.';

    /** A refused email is a status like any other, because an error page would show that the address has an account. */
    public function send(string $email): string
    {
        return app(Timebox::class)->call(fn () => Password::sendResetLink(
            self::credentials($email),
            function (User $user, string $token) {
                try {
                    $user->notify(new EmailLink($this, $token));
                } catch (Throwable $exception) {
                    report($exception);
                    // Left in place, the token nobody received would refuse another try for a minute.
                    Password::deleteToken($user);

                    return self::NOT_SENT;
                }

                return null;
            }
        ), self::minimumRequestMicroseconds());
    }

    /** Long enough to hide the token hashing, and the SMTP send too while emails are not queued. */
    public static function minimumRequestMicroseconds(): int
    {
        return QueuedEmails::connection() === 'sync' ? 3_000_000 : 1_000_000;
    }

    public function user(string $email, string $token): ?User
    {
        $user = Password::getUser(self::credentials($email));

        return $user instanceof User && Password::tokenExists($user, $token) ? $user : null;
    }

    public function url(string $token, string $email): string
    {
        $path = route(match ($this) {
            self::ResetPassword => 'password.reset',
            self::LoginLink => 'login-link.show',
        }, ['token' => $token, 'email' => $email], false);

        return rtrim((string) config('app.url'), '/').$path;
    }

    /** @return array<int|string, mixed> */
    public static function credentials(string $email): array
    {
        // Accounts from before addresses were unique ignoring case may differ only in case, so an exact match comes first.
        return [fn ($query) => $query
            ->whereRaw('lower(email) = ?', [Str::lower($email)])
            ->where('role', '!=', UserRole::Ensemble)
            ->orderByRaw('email = ? desc', [$email])];
    }
}
