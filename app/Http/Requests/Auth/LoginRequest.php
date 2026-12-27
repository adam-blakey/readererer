<?php

namespace App\Http\Requests\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array|string> */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /** @throws ValidationException */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        if (! Auth::attempt($this->credentials(), $this->boolean('remember_me'))) {
            RateLimiter::increment($this->throttleKey());
            RateLimiter::increment($this->ipThrottleKey());

            if ($key = $this->accountThrottleKey()) {
                $this->ensureIsNotRateLimited([$key => 50]);

                if (RateLimiter::increment($key, 3600) === 50) {
                    Log::warning('Login failures reached the account limit', ['user_id' => $this->accountId()]);
                }
            }

            throw ValidationException::withMessages([
                'username' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /** @return array<string, mixed> */
    private function credentials(): array
    {
        $credentials = $this->only('username', 'password');

        if (User::where('username', $credentials['username'])->exists()) {
            return $credentials;
        }

        $id = $this->accountIdByEmail();

        return $id ? ['id' => $id, 'password' => $credentials['password']] : $credentials;
    }

    private function accountIdByEmail(): ?int
    {
        $ids = User::whereRaw('lower(email) = ?', [Str::lower($this->string('username'))])
            ->where('role', '!=', UserRole::Ensemble)
            ->limit(2)
            ->pluck('id');

        return $ids->count() === 1 ? $ids->first() : null;
    }

    // Failures against one account from any address, whether the username or the email was typed. Only wrong passwords are refused once it is hit, so a spray cannot lock the member out.
    public function accountThrottleKey(): ?string
    {
        $id = $this->accountId();

        return $id ? 'login-failures|user|'.$id : null;
    }

    private function accountId(): ?int
    {
        return User::where('username', $this->string('username'))->value('id')
            ?? $this->accountIdByEmail();
    }

    /**
     * @param  array<string, int>|null  $limits
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(?array $limits = null): void
    {
        $key = collect($limits ?? [$this->throttleKey() => 5, $this->ipThrottleKey() => 20])
            ->search(fn (int $max_attempts, string $key) => RateLimiter::tooManyAttempts($key, $max_attempts));

        if ($key === false) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($key);

        throw ValidationException::withMessages([
            'username' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('username')).'|'.$this->ip());
    }

    // Only failures count and a success does not clear it, so a shared login used by many people at one address is not locked out.
    public function ipThrottleKey(): string
    {
        return 'login-failures|'.$this->ip();
    }
}
