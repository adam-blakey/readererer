<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

function seed_session(User $user, ?string $id = null): string
{
    $id ??= Str::random(40);
    DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

    return $id;
}

beforeEach(fn () => config(['session.driver' => 'database']));

test('changing your own password ends your other sessions and keeps you signed in', function () {
    $user = make_user();
    $token = $user->remember_token;
    $this->actingAs($user)->get(route('password.edit'));
    $other = seed_session($user);

    $this->put(route('password.update'), ['current_password' => 'password', 'password' => 'a-new-Password-123', 'password_confirmation' => 'a-new-Password-123'])
        ->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('id', $other)->exists())->toBeFalse()
        ->and($user->fresh()->remember_token)->not->toBe($token);
    $this->get(route('dashboard'))->assertOk();
});

test('turning on two-factor ends your other sessions', function () {
    $user = make_user();
    $token = $user->remember_token;
    $this->actingAs($user)->get(route('two-factor.edit'));
    $other = seed_session($user);
    $code = app(Google2FA::class)->getCurrentOtp(session('two_factor.setup_secret'));

    $this->post(route('two-factor.store'), ['password' => 'password', 'code' => $code])->assertRedirect(route('two-factor.edit'));

    expect(DB::table('sessions')->where('id', $other)->exists())->toBeFalse()
        ->and($user->fresh()->remember_token)->not->toBe($token);
    $this->get(route('two-factor.edit'))->assertOk();
});

test('resetting a password ends every session', function () {
    $user = make_user();
    $token = $user->remember_token;
    $session = seed_session($user);
    $bystander = seed_session(make_user());

    $this->post('/reset-password', [
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => 'a-new-Password-123',
        'password_confirmation' => 'a-new-Password-123',
    ])->assertSessionHasNoErrors();

    expect(DB::table('sessions')->where('id', $session)->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', $bystander)->exists())->toBeTrue()
        ->and($user->fresh()->remember_token)->not->toBe($token);
});
