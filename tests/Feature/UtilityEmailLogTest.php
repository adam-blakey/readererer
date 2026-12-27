<?php

use App\Casts\Encrypted;
use App\Enums\EmailLinkType;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Models\EmailLog;
use App\Models\Term;
use App\Models\TermDate;
use App\Notifications\EmailChange;
use App\Notifications\EmailLink;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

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
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);

    $this->actingAs($member)->put(route('users.update', $member), [
        'first_name' => $member->first_name,
        'last_name' => $member->last_name,
        'email' => 'new@example.com',
        'role' => $member->role->value,
    ]);

    $recipients = EmailLog::where('mailable_class', EmailChange::class)->with('recipients')->get()->flatMap->recipients;
    expect($recipients->pluck('user_id', 'email')->all())->toEqualCanonicalizing(['new@example.com' => $member->id, 'old@example.com' => $member->id]);
});

test('an email address changed by an admin is recorded against the member', function () {
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);

    $this->actingAs(make_user(UserRole::Admin))->withSession(['auth.password_confirmed_at' => time()])->put(route('users.update', $member), [
        'first_name' => $member->first_name,
        'last_name' => $member->last_name,
        'email' => 'new@example.com',
        'role' => $member->role->value,
    ])->assertSessionHasNoErrors();

    expect(EmailLog::sole()->recipients->sole())->user_id->toBe($member->id)->email->toBe('old@example.com');
});

test('the email change migration links recipients to their users and clears the addresses of nobody', function () {
    $member = make_user(UserRole::Member, ['email' => 'Ada@example.com']);
    $recipient = fn (string $class, string $email) => EmailLog::create(['mailable_class' => $class, 'status' => EmailStatus::Sent])
        ->recipients()->create(['name' => 'Ada', 'email' => $email, 'status' => EmailStatus::Sent]);
    $current = $recipient(EmailChange::class, 'ada@example.com');
    $former = $recipient(EmailChange::class, 'former@example.com');
    $other = $recipient('X', 'former@example.com');
    $unreadable = $recipient(EmailChange::class, 'ada@example.com');
    DB::table('email_recipients')->where('id', $unreadable->id)->update(['email' => Encrypted::PREFIX.'unreadable']);

    (require database_path('migrations/2026_12_26_200000_link_email_change_recipients_to_users.php'))->up();

    expect($current->fresh()->only('user_id', 'name', 'email'))->toBe(['user_id' => $member->id, 'name' => 'Ada', 'email' => 'ada@example.com'])
        ->and($former->fresh()->only('user_id', 'name', 'email'))->toBe(['user_id' => null, 'name' => null, 'email' => null])
        ->and($other->fresh()->email)->toBe('former@example.com')
        ->and($unreadable->fresh()->getRawOriginal('email'))->toBe(Encrypted::PREFIX.'unreadable');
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
