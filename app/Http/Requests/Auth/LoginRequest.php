<?php

namespace App\Http\Requests\Auth;

use App\Enums\UserRole;
use App\Features\LoginWithEmail;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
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
            RateLimiter::hit($this->throttleKey());
            RateLimiter::hit($this->ipThrottleKey());

            if ($key = $this->accountThrottleKey()) {
                RateLimiter::hit($key, 3600);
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

        if (! Feature::active(LoginWithEmail::class) || User::where('username', $credentials['username'])->exists()) {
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

    // Failures against one account from any address, whether the username or the email was typed. The hourly window is long and the cap high so an attacker cannot easily lock a member out.
    public function accountThrottleKey(): ?string
    {
        $id = User::where('username', $this->string('username'))->value('id')
            ?? (Feature::active(LoginWithEmail::class) ? $this->accountIdByEmail() : null);

        return $id ? 'login-failures|user|'.$id : null;
    }

    /** @throws ValidationException */
    public function ensureIsNotRateLimited(): void
    {
        $limits = [$this->throttleKey() => 5, $this->ipThrottleKey() => 20];

        if ($account_key = $this->accountThrottleKey()) {
            $limits[$account_key] = 50;
        }

        $key = collect($limits)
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
