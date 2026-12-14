<?php

use App\Enums\EmailLinkType;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Features\VerifyEmailChanges;
use App\Models\EmailLog;
use App\Models\Term;
use App\Models\TermDate;
use App\Notifications\EmailChange;
use App\Notifications\EmailLink;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Laravel\Pennant\Feature;

test('a password reset email is recorded without its token', function () {
    $user = make_user(UserRole::Member, ['email' => 'ada@example.com']);
    $token = null;
    Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$token) {
        $token = $event->notification->token;
    });

    $this->post(route('password.email'), ['email' => 'ada@example.com']);

    $log = EmailLog::sole();
    expect($log)
        ->mailable_class->toBe(EmailLink::class)
        ->mailable_args->toBe(['type' => EmailLinkType::ResetPassword->name])
        ->status->toBe(EmailStatus::Sent)
        ->term_date_id->toBeNull()
        ->type_label->toBe('Password reset')
        ->and($log->recipients)->toHaveCount(1)
        ->and($log->recipients->first())
        ->user_id->toBe($user->id)
        ->email->toBe('ada@example.com')
        ->status->toBe(EmailStatus::Sent)
        ->view_uuid->toBeNull();

    expect($token)->not->toBeNull()
        ->and(json_encode([$log->getAttributes(), $log->recipients->first()->getAttributes()]))->not->toContain($token);
});

test('a login link email is recorded and labelled', function () {
    make_user(UserRole::Member, ['email' => 'ada@example.com']);

    $this->post(route('login-link.email'), ['email' => 'ada@example.com']);

    expect(EmailLog::sole()->type_label)->toBe('Login link');
});

test('an email address change is recorded for the new and the old address', function () {
    config(['app.readererer_feature_flags' => [VerifyEmailChanges::class => ['enabled' => true]]]);
    Feature::flushCache();
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);

    $this->actingAs($member)->put(route('users.update', $member), [
        'first_name' => $member->first_name,
        'last_name' => $member->last_name,
        'email' => 'new@example.com',
        'role' => $member->role->value,
    ]);

    $recipients = EmailLog::where('mailable_class', EmailChange::class)->with('recipients')->get()->flatMap->recipients;
    expect($recipients->pluck('user_id', 'email')->all())->toEqualCanonicalizing(['new@example.com' => null, 'old@example.com' => $member->id]);
});

test('an email sent by the dispatcher is logged once', function () {
    $driver = make_user(UserRole::Member);
    $termDate = TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => '2026-06-01 19:00:00',
        'end_datetime' => '2026-06-01 21:00:00',
        'van_driver_id' => $driver->id,
    ]);

    $this->actingAs(make_user(UserRole::Admin))->post(route('term-dates.send-van-driver-reminder', $termDate));

    expect(EmailLog::count())->toBe(1);
});

test('the notifications page lists a utility email without a date or resend button', function () {
    make_user(UserRole::Member, ['email' => 'ada@example.com']);
    $this->post(route('password.email'), ['email' => 'ada@example.com']);
    EmailLog::sole()->recipients()->update(['status' => EmailStatus::Failed]);

    $this->actingAs(make_user(UserRole::Admin))->get(route('notifications.index'))
        ->assertOk()
        ->assertSee('Password reset')
        ->assertDontSee('Resend to failed recipients');
});
