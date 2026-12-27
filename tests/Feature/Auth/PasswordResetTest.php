<?php

use App\Enums\EmailLinkType;
use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\EmailLink;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;

test('reset password link screen can be rendered', function () {
    $response = $this->get('/forgot-password');

    $response->assertStatus(200);
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->followingRedirects()
        ->from('/forgot-password')
        ->post('/forgot-password', ['email' => $user->email])
        ->assertSee(__('If :email belongs to an account, a password reset link has been sent to it.', ['email' => $user->email]));

    Notification::assertSentTo($user, EmailLink::class, fn (EmailLink $notification) => $notification->type === EmailLinkType::ResetPassword);
});

test('email links use the site address, not the request host', function () {
    Notification::fake();
    config(['app.url' => 'https://site.example']);

    $user = User::factory()->create();

    $this->withServerVariables(['HTTP_HOST' => 'evil.tld'])->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, EmailLink::class, function (EmailLink $notification) use ($user) {
        $url = $notification->type->url('token', $user->email);

        return str_starts_with($url, 'https://site.example/') && ! str_contains($url, 'evil.tld');
    });
});

test('an unknown email gets the same answer as a known one', function () {
    Notification::fake();

    $this->post('/forgot-password', ['email' => 'nobody@example.org'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status', __('If :email belongs to an account, a password reset link has been sent to it.', ['email' => 'nobody@example.org']));

    Notification::assertNothingSent();
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, EmailLink::class, function ($notification) {
        $response = $this->get('/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, EmailLink::class, function ($notification) use ($user) {
        $response = $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'a-new-Password-123',
            'password_confirmation' => 'a-new-Password-123',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $this->get(route('login'))->assertSee(__(Password::PASSWORD_RESET));

        return true;
    });
});

test('a password can be reset with the email address typed in another case', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'Jo.Example@example.com']);

    $this->post('/forgot-password', ['email' => 'jo.example@example.com']);
    $this->post('/forgot-password', ['email' => 'JO.EXAMPLE@example.com']);

    Notification::assertSentToTimes($user, EmailLink::class, 1);
    $this->post('/reset-password', [
        'token' => Notification::sent($user, EmailLink::class)->first()->token,
        'email' => 'jo.example@EXAMPLE.com',
        'password' => 'a-new-Password-123',
        'password_confirmation' => 'a-new-Password-123',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect(Hash::check('a-new-Password-123', $user->fresh()->password))->toBeTrue();
});

test('of two accounts whose addresses differ only in case, the exact match gets the link', function () {
    Notification::fake();
    User::factory()->create(['email' => 'Jo.Example@example.com']);
    $exact = User::factory()->create(['email' => 'jo.example@example.com']);

    $this->post('/forgot-password', ['email' => 'jo.example@example.com']);

    Notification::assertSentTo($exact, EmailLink::class);
    Notification::assertCount(1);
});

test('resetting a password clears a pending forced change', function () {
    Notification::fake();

    $user = User::factory()->create();
    $user->forceFill(['must_change_password' => true])->save();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, EmailLink::class, function ($notification) use ($user) {
        $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ]);

        return true;
    });

    expect($user->refresh()->must_change_password)->toBeFalse();
});

test('shared ensemble logins cannot get or use a password reset link', function () {
    Notification::fake();
    $shared = User::factory()->create(['role' => UserRole::Ensemble]);

    $this->post('/forgot-password', ['email' => $shared->email])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('status');
    $this->post('/forgot-password', ['email' => strtoupper($shared->email)]);
    Notification::assertNothingSent();

    // Even with a valid token, for instance from a link sent before the account became shared.
    $this->post('/reset-password', [
        'token' => Password::createToken($shared),
        'email' => $shared->email,
        'password' => 'new-password',
        'password_confirmation' => 'new-password',
    ])->assertSessionHasErrors('email');

    expect(Hash::check('new-password', $shared->fresh()->password))->toBeFalse();
});

test('login and reset link requests take the same minimum time whether or not the address has an account', function (string $url) {
    Notification::fake();
    $user = User::factory()->create();

    $this->post($url, ['email' => $user->email]);
    $this->post($url, ['email' => 'nobody@example.org']);

    expect(app(Timebox::class)->durations)->toBe([EmailLinkType::MINIMUM_REQUEST_MICROSECONDS, EmailLinkType::MINIMUM_REQUEST_MICROSECONDS]);
    Notification::assertSentToTimes($user, EmailLink::class, 1);
})->with(['/forgot-password', '/login/email']);

test('a signed-in user can request a reset link, even while held on the change password or two-factor page', function (array $attributes, string $setting) {
    Notification::fake();
    config(['app.readererer_two_factor' => $setting]);
    $user = make_user(attributes: $attributes);

    $this->actingAs($user)
        ->get(route('password.request'))
        ->assertOk()
        ->assertSee('value="'.$user->email.'"', false);

    $this->post(route('password.email'), ['email' => $user->email])->assertSessionHasNoErrors();
    Notification::assertSentTo($user, EmailLink::class, function ($notification) {
        $this->get(route('password.reset', $notification->token))->assertOk();

        return true;
    });
})->with([
    'signed in' => [[], 'off'],
    'must change password' => [['must_change_password' => true], 'off'],
    'two-factor enforced' => [[], 'enforce'],
]);
