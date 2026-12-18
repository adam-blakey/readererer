<?php

use App\Contracts\EmailSender;
use App\Enums\UserRole;
use App\Mail\TestReminderMail;
use App\Services\EmailSenders\SmtpEmailSender;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    app()->bind(EmailSender::class, SmtpEmailSender::class);
    Cache::forget('test_reminder');
    Cache::forget('test_reminder_result');
});

test('a scheduled test reminder is sent to the given address once its time has come', function () {
    config(['app.readererer_reminder_minutes' => 0]);
    $admin = make_user(UserRole::Admin);
    $at = now()->addHour()->startOfMinute();

    $this->actingAs($admin)->post(route('settings.test-reminder'), [
        'test_reminder_at' => ['date' => $at->format('Y-m-d'), 'time' => $at->format('H:i')],
        'test_reminder_email' => 'someone@example.com',
    ])->assertSessionHasNoErrors()->assertRedirect(route('settings.test-reminder.create'));

    $this->actingAs($admin)->get(route('settings.test-reminder.create'))->assertSee('A test reminder to someone@example.com is scheduled for');

    $this->artisan('reminders:send');
    Mail::assertNothingSent();

    $this->travelTo($at);
    $this->artisan('reminders:send');
    $this->artisan('reminders:send');

    Mail::assertSentCount(1);
    Mail::assertSent(TestReminderMail::class, fn ($mail) => $mail->hasTo('someone@example.com')
        && str_contains($mail->render(), 'Automatic reminders are turned off'));
    $this->actingAs($admin)->get(route('settings.test-reminder.create'))
        ->assertSee('The last test reminder was sent to someone@example.com at')
        ->assertDontSee('is scheduled for');
});

test('the settings page links to the test reminder page', function () {

    $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))
        ->assertSee(route('settings.test-reminder.create'));
    $this->actingAs(make_user(UserRole::Moderator))->get(route('settings.test-reminder.create'))->assertForbidden();
});

test('a test reminder needs a valid address and time', function () {

    $this->actingAs(make_user(UserRole::Admin))->post(route('settings.test-reminder'), [
        'test_reminder_at' => ['date' => '', 'time' => ''],
        'test_reminder_email' => 'not an address',
    ])->assertSessionHasErrors(['test_reminder_at', 'test_reminder_email']);

    expect(Cache::get('test_reminder'))->toBeNull();
});

test('a test reminder states the reminder times for rehearsals and concerts', function (int $rehearsal, string $mode, ?int $concert, array $expected) {
    config(['app.readererer_reminder_minutes' => $rehearsal, 'app.readererer_concert_reminders' => $mode, 'app.readererer_concert_reminder_minutes' => $concert]);

    $html = (new TestReminderMail(now()))->render();

    foreach ($expected as $text) {
        expect($html)->toContain($text);
    }
})->with([
    'both set' => [90, 'custom', 1440, ['sent 1 hour 30 minutes before each rehearsal', 'sent 1 day before each concert']],
    'concerts follow rehearsals' => [60, 'same', null, ['sent 1 hour before each rehearsal', 'sent 1 hour before each concert']],
    'concerts follow rehearsals and ignore a stale custom time' => [60, 'same', 1440, ['sent 1 hour before each rehearsal', 'sent 1 hour before each concert']],
    'concerts off' => [60, 'off', null, ['sent 1 hour before each rehearsal', 'turned off for concerts']],
    'concerts only' => [0, 'custom', 120, ['turned off for rehearsals', 'sent 2 hours before each concert']],
    'rehearsals off turns concerts off too' => [0, 'same', null, ['Automatic reminders are turned off, so']],
    'both off' => [0, 'off', null, ['Automatic reminders are turned off, so']],
]);
