<?php

use App\Enums\UserRole;
use App\Models\User;
use App\Notifications\EmailChange;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

function profile_fields(User $user, array $overrides = []): array
{
    return array_merge(['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'role' => $user->role->value], $overrides);
}

function confirm_email_url(User $user, string $email, int $minutes = 60): string
{
    return URL::temporarySignedRoute('users.email.confirm', now()->addMinutes($minutes), ['user' => $user, 'email' => $email, 'from' => $user->email]);
}

test('an email address that differs only in case is taken', function (UserRole $role, bool $own) {
    make_user(UserRole::Member, ['email' => 'victim@example.com']);
    $editor = make_user($role);
    $user = $own ? $editor : make_user(UserRole::Member);

    $this->actingAs($editor)->put(route('users.update', $user), profile_fields($user, ['email' => 'Victim@Example.COM']))
        ->assertSessionHasErrors('email')
        ->assertSessionDoesntHaveErrors('role');

    expect($user->fresh()->email)->not->toBe('Victim@Example.COM');
})->with([
    'own profile' => [UserRole::Member, true],
    'managed user' => [UserRole::Admin, false],
]);

test('creating a user rejects an email address that differs only in case', function () {
    make_user(UserRole::Member, ['email' => 'ada@example.com']);

    $this->actingAs(make_user(UserRole::Admin))->post(route('users.store'), [
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ADA@example.com',
        'role' => UserRole::Member->value,
    ])->assertSessionHasErrors('email');

    $this->artisan('user:create', ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'Ada@Example.com'])->assertFailed();
});

test('a member keeps their own address while only its case changes', function () {
    $member = make_user(UserRole::Member, ['email' => 'ada@example.com']);

    $this->actingAs($member)->put(route('users.update', $member), profile_fields($member, ['email' => 'Ada@example.com']))
        ->assertSessionHasNoErrors();

    expect($member->fresh()->email)->toBe('Ada@example.com');
});

test('a member\'s new email address waits for the link sent to it', function () {
    Notification::fake();
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);

    $this->actingAs($member)->put(route('users.update', $member), profile_fields($member, ['email' => 'new@example.com', 'first_name' => 'Renamed']))
        ->assertRedirect(route('users.show', $member))
        ->assertSessionHas('status', 'We have emailed a link to new@example.com. Your email address will change once you open it.');

    expect($member->fresh())->email->toBe('old@example.com')->first_name->toBe('Renamed');
    Notification::assertSentOnDemand(EmailChange::class, fn (EmailChange $notification, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'new@example.com'
        && str_contains($notification->toMail($notifiable)->actionUrl, 'email=new%40example.com'));
    Notification::assertSentTo($member, EmailChange::class, fn (EmailChange $notification) => $notification->toMail($member)->actionUrl === null);

    $this->get(confirm_email_url($member, 'new@example.com'))
        ->assertRedirect(route('users.show', $member))
        ->assertSessionHas('status');

    expect($member->fresh()->email)->toBe('new@example.com');
});

test('a moderator or admin changing someone else\'s email address saves it straight away and tells the old address', function (UserRole $role) {
    Notification::fake();
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);

    $this->actingAs(make_user($role))->put(route('users.update', $member), profile_fields($member, ['email' => 'new@example.com']));

    expect($member->fresh()->email)->toBe('new@example.com');
    Notification::assertSentOnDemandTimes(EmailChange::class, 1);
    Notification::assertSentOnDemand(EmailChange::class, function (EmailChange $notification, array $channels, AnonymousNotifiable $notifiable) {
        $mail = $notification->toMail($notifiable);

        return $notifiable->routes['mail'] === 'old@example.com'
            && $mail->actionUrl === null
            && in_array('A moderator or administrator changed the email address of your '.config('app.name').' account to new@example.com.', $mail->introLines, true);
    });
})->with([UserRole::Moderator, UserRole::Admin]);

test('a confirmation link is refused when tampered with, expired, opened by someone else or taken meanwhile', function () {
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);

    $this->actingAs($member)->get(str_replace('new%40', 'evil%40', confirm_email_url($member, 'new@example.com')))->assertForbidden();
    $this->actingAs($member)->get(confirm_email_url($member, 'new@example.com', -1))->assertForbidden();
    $this->actingAs(make_user(UserRole::Member))->get(confirm_email_url($member, 'new@example.com'))->assertForbidden();

    make_user(UserRole::Member, ['email' => 'New@example.com']);
    $this->actingAs($member)->get(confirm_email_url($member, 'new@example.com'))->assertSessionHasErrors('email');

    expect($member->fresh()->email)->toBe('old@example.com');
});

test('a confirmation link works once and is refused once the address has changed', function (bool $used) {
    Notification::fake();
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);
    $this->actingAs($member)->put(route('users.update', $member), profile_fields($member, ['email' => 'new@example.com']));
    $url = null;
    Notification::assertSentOnDemand(EmailChange::class, function (EmailChange $notification, array $channels, AnonymousNotifiable $notifiable) use (&$url) {
        $url = $notification->toMail($notifiable)->actionUrl;

        return true;
    });

    if ($used) {
        $this->get($url)->assertSessionHasNoErrors();
        expect($member->fresh()->email)->toBe('new@example.com');
    } else {
        $this->actingAs(make_user(UserRole::Admin))->put(route('users.update', $member), profile_fields($member, ['email' => 'other@example.com']))->assertSessionHasNoErrors();
    }
    $before = $member->fresh()->email;

    $this->actingAs($member)->get($url)->assertRedirect(route('users.show', $member))->assertSessionHasErrors('email');

    expect($member->fresh()->email)->toBe($before);
})->with(['used' => true, 'changed another way' => false]);

test('a signed-out member opening the link logs in and comes back to it', function () {
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);
    $url = confirm_email_url($member, 'new@example.com');

    $login = $this->get($url)->assertRedirect()->headers->get('Location');
    parse_str(parse_url($login, PHP_URL_QUERY), $query);

    $this->actingAs($member)->get(route($query['redirect'], $query['parameters']))->assertRedirect(route('users.show', $member));

    expect($member->fresh()->email)->toBe('new@example.com');
});

test('an email address can be removed', function (UserRole $role, bool $own) {
    Notification::fake();
    $editor = make_user($role, ['email' => 'ada@example.com']);
    $user = $own ? $editor : make_user(UserRole::Member, ['email' => 'grace@example.com']);

    $this->actingAs($editor)->put(route('users.update', $user), profile_fields($user, ['email' => '']))
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBeNull();
    if ($own) {
        Notification::assertNothingSent();
    } else {
        Notification::assertSentOnDemand(EmailChange::class, fn (EmailChange $notification, array $channels, AnonymousNotifiable $notifiable) => $notifiable->routes['mail'] === 'grace@example.com'
            && in_array('A moderator or administrator removed the email address from your '.config('app.name').' account.', $notification->toMail($notifiable)->introLines, true));
    }
})->with([
    'own profile' => [UserRole::Member, true],
    'managed user' => [UserRole::Admin, false],
]);
