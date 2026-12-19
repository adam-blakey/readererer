<?php

use App\Contracts\EmailSender;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Mail\AttendanceListMail;
use App\Mail\VanDriverReminderMail;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\TermDate;
use Illuminate\Support\Facades\Mail;

function failed_van_driver_log(): EmailLog
{
    $driver = make_user(UserRole::Member);
    $termDate = TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => now()->subMonths(6)->setTime(19, 0),
        'end_datetime' => now()->subMonths(6)->setTime(21, 0),
        'van_driver_id' => $driver->id,
    ]);

    $log = EmailLog::create([
        'term_date_id' => $termDate->id,
        'mailable_class' => VanDriverReminderMail::class,
        'subject' => 'Van',
        'status' => EmailStatus::Failed,
    ]);
    $log->recipients()->create(['user_id' => $driver->id, 'name' => $driver->name, 'email' => $driver->email, 'status' => EmailStatus::Failed]);

    return $log;
}

test('an admin resends a failed notification to its failed recipients as a new log', function () {
    Mail::fake();
    config(['app.readererer_van_drivers' => true]);
    $log = failed_van_driver_log();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('notifications.index'))->assertSee(__('Resend to failed recipients'));

    $this->actingAs($admin)->post(route('notifications.resend', $log))->assertRedirect()->assertSessionHas('status');

    Mail::assertSent(VanDriverReminderMail::class, 1);
    $new = EmailLog::where('id', '!=', $log->id)->sole();
    expect($new->status)->toBe(EmailStatus::Sent)
        ->and($new->term_date_id)->toBe($log->term_date_id);
});

test('only admins can resend notifications', function () {
    $log = failed_van_driver_log();

    $this->actingAs(make_user(UserRole::Moderator))->post(route('notifications.resend', $log))->assertForbidden();
});

test('a failed notification stops offering a resend once a resend reaches its failed recipients', function () {
    Mail::fake();
    config(['app.readererer_van_drivers' => true]);
    $log = failed_van_driver_log();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->post(route('notifications.resend', $log))->assertSessionHas('status');

    expect($log->failedRecipients()->count())->toBe(0);
    $this->actingAs($admin)->get(route('notifications.index'))->assertDontSee(__('Resend to failed recipients'));

    $this->actingAs($admin)->post(route('notifications.resend', $log))->assertSessionHas('warning', __('This notification cannot be resent.'));
    Mail::assertSent(VanDriverReminderMail::class, 1);
});

test('a resend that fails again reports the failure instead of success', function () {
    config(['app.readererer_van_drivers' => true]);
    $this->mock(EmailSender::class, fn ($mock) => $mock->shouldReceive('send')->andThrow(new RuntimeException('SMTP down')));
    $log = failed_van_driver_log();

    $this->actingAs(make_user(UserRole::Admin))->post(route('notifications.resend', $log))
        ->assertRedirect()
        ->assertSessionMissing('status')
        ->assertSessionHas('error', fn ($message) => str_contains($message, 'could not be sent to 1 recipient'));
});

test('a resent attendance list is for the same ensemble', function () {
    Mail::fake();
    $ensemble = Ensemble::factory()->create();
    Ensemble::factory()->create();
    $admin = make_user(UserRole::Member);
    $termDate = TermDate::forceCreate(['term_id' => Term::factory()->create()->id, 'start_datetime' => now()->subMonths(6)->setTime(19, 0), 'end_datetime' => now()->subMonths(6)->setTime(21, 0)]);
    $log = EmailLog::create(['term_date_id' => $termDate->id, 'mailable_class' => AttendanceListMail::class, 'mailable_args' => ['ensemble_id' => $ensemble->id], 'subject' => 'List', 'status' => EmailStatus::Failed]);
    $log->recipients()->create(['user_id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email, 'status' => EmailStatus::Failed]);

    $this->actingAs(make_user(UserRole::Admin))->post(route('notifications.resend', $log))->assertSessionHas('status');

    Mail::assertSent(AttendanceListMail::class, fn ($mail) => $mail->ensemble->is($ensemble));
    expect(EmailLog::latest('id')->first()->mailable_args)->toBe(['ensemble_id' => $ensemble->id]);
});
