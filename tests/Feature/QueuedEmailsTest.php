<?php

use App\Enums\AttendanceStatus;
use App\Enums\EmailLinkType;
use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Features\QueuedEmails;
use App\Mail\AttendanceChangedMail;
use App\Mail\AttendanceListMail;
use App\Mail\VanDriverDatesChangedMail;
use App\Mail\VanDriverReminderMail;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use App\Models\TermDate;
use App\Models\User;
use App\Notifications\EmailChange;
use App\Services\AttendanceFollowUps;
use App\Services\EmailDispatcher;
use App\Services\RosterAlerts;
use App\Support\SystemChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;

beforeEach(function () {
    Storage::fake('local');
    config([
        'queue.default' => 'database',
        'queue.failed.driver' => 'null',
        'app.readererer_feature_flags.'.QueuedEmails::class => ['enabled' => true],
    ]);
    Feature::flushCache();
});

function work_email_queue(): void
{
    test()->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();
}

function break_mail_server(): void
{
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
    Mail::purge();
}

function mend_mail_server(): void
{
    config(['mail.default' => 'array']);
}

function sent_messages(): array
{
    return Mail::mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($message) => $message->getOriginalMessage()->getTo()[0]->getAddress())->all();
}

function queue_van_reminder(?User $driver = null): EmailLog
{
    $driver ??= make_user();
    $termDate = make_term_date();
    $termDate->updateQuietly(['van_driver_id' => $driver->id]);

    test()->actingAs(make_user(UserRole::Admin))->post(route('term-dates.send-van-driver-reminder', $termDate));

    return EmailLog::latest('id')->first();
}

test('an email waits as pending until the worker sends it', function () {
    $driver = make_user(attributes: ['email' => 'ada@example.com']);
    $log = queue_van_reminder($driver);

    expect(session('status'))->toBe('The email is queued for 1 recipient. Notifications shows when it has been sent.')
        ->and($log->status)->toBe(EmailStatus::Pending)
        ->and($log->recipients->sole()->status)->toBe(EmailStatus::Pending)
        ->and(sent_messages())->toBe([]);
    $this->get(route('notifications.index'))->assertSee('Pending')->assertDontSee('Resend to failed recipients');
    $this->get(route('term-dates.show', $log->term_date_id))->assertOk();

    work_email_queue();

    expect(sent_messages())->toBe(['ada@example.com'])
        ->and($log->fresh()->status)->toBe(EmailStatus::Sent)
        ->and($log->recipients()->sole()->status)->toBe(EmailStatus::Sent)
        ->and(DB::table('jobs')->count())->toBe(0);
    $this->get(route('emails.show', $log->recipients()->sole()->view_uuid))->assertOk();
});

test('with the flag off an email is sent before the page answers', function () {
    config(['app.readererer_feature_flags.'.QueuedEmails::class => ['enabled' => false]]);
    Feature::flushCache();

    expect(queue_van_reminder()->status)->toBe(EmailStatus::Sent)
        ->and(session('status'))->toStartWith('Van driver reminder sent to')
        ->and(DB::table('jobs')->count())->toBe(0);
});

test('queued emails hold no names, addresses or tokens in the clear', function () {
    $driver = make_user(attributes: ['first_name' => 'Zebedee', 'email' => 'zebedee@example.com']);
    $termDate = make_term_date();
    app(EmailDispatcher::class)->send($termDate, collect([$driver]), fn () => new AttendanceChangedMail($termDate, Ensemble::factory()->create(), [['name' => 'Zebedee', 'from' => 'Unknown', 'to' => 'Attending']]));
    EmailLinkType::LoginLink->send('zebedee@example.com');
    $driver->notify(new EmailChange($driver, 'zebedee@example.org'));

    expect(DB::table('jobs')->count())->toBe(3)
        ->and(DB::table('jobs')->pluck('payload')->implode(''))->not->toContain('ebedee')->not->toContain('LoginLink');
});

test('a login link is queued, sent and logged', function () {
    make_user(attributes: ['email' => 'ada@example.com']);

    $this->post(route('login-link.email'), ['email' => 'ada@example.com'])->assertSessionHas('status');
    expect(EmailLog::count())->toBe(0)->and(DB::table('jobs')->count())->toBe(1);

    work_email_queue();
    expect(sent_messages())->toBe(['ada@example.com'])->and(EmailLog::sole()->status)->toBe(EmailStatus::Sent);
});

test('a login link is tried three times and leaves no failed job behind', function () {
    break_mail_server();
    make_user(attributes: ['email' => 'ada@example.com']);
    EmailLinkType::LoginLink->send('ada@example.com');

    foreach ([1, 1, 0] as $left) {
        work_email_queue();
        expect(DB::table('jobs')->count())->toBe($left);
        $this->travel(11)->seconds();
    }

    expect(DB::table('failed_jobs')->count())->toBe(0);
});

test('a failed copy is recorded and can be resent once', function () {
    break_mail_server();
    $log = queue_van_reminder();
    work_email_queue();

    $recipient = $log->recipients()->sole();
    expect($log->fresh()->status)->toBe(EmailStatus::Failed)
        ->and($recipient->status)->toBe(EmailStatus::Failed)
        ->and($recipient->error_message)->toContain('Connection could not be established')
        ->and($recipient->view_uuid)->toBeNull();

    mend_mail_server();
    $this->post(route('notifications.resend', $log))->assertSessionHas('status');
    $this->post(route('notifications.resend', $log))->assertSessionHas('warning');
    work_email_queue();

    expect(sent_messages())->toHaveCount(1);
});

test('the log stays pending until every copy is settled', function () {
    $termDate = make_term_date();
    $users = collect([make_user(attributes: ['email' => 'not-an-address']), make_user(attributes: ['email' => 'ada@example.com'])]);
    $log = app(EmailDispatcher::class)->send($termDate, $users, fn () => new VanDriverReminderMail($termDate, $users[0]));

    $this->artisan('queue:work', ['--once' => true, '--sleep' => 0]);
    expect($log->fresh()->status)->toBe(EmailStatus::Pending);

    work_email_queue();
    expect($log->fresh()->status)->toBe(EmailStatus::Failed)
        ->and($log->recipients()->pluck('status')->all())->toBe([EmailStatus::Failed, EmailStatus::Sent]);
});

test('a copy whose worker was killed is marked failed, unless it had been sent', function (EmailStatus $status, EmailStatus $expected) {
    $log = queue_van_reminder();
    $log->recipients()->update(['status' => $status]);
    DB::table('jobs')->update(['attempts' => 1, 'reserved_at' => now()->subMinutes(5)->timestamp]);

    work_email_queue();

    expect($log->fresh()->status)->toBe($expected)
        ->and($log->recipients()->sole()->status)->toBe($expected)
        ->and(sent_messages())->toBe([]);
})->with([
    'while sending' => [EmailStatus::Pending, EmailStatus::Failed],
    'after sending' => [EmailStatus::Sent, EmailStatus::Sent],
]);

test('a queued email is not sent to someone erased meanwhile', function () {
    $driver = make_user();
    $log = queue_van_reminder($driver);
    $this->withSession(['auth.password_confirmed_at' => time()])->delete(route('users.erase', $driver), ['confirm_name' => $driver->name])->assertSessionHasNoErrors();

    work_email_queue();

    expect(sent_messages())->toBe([])->and($log->fresh()->status)->toBe(EmailStatus::Failed);
});

test('a setup group mailing list and an archived former driver still get their queued emails', function () {
    $group = SetupGroup::factory()->create(['mailing_list_email' => 'setup@example.org']);
    $termDate = make_term_date();
    $termDate->updateQuietly(['setup_group_id' => $group->id]);
    $this->actingAs(make_user(UserRole::Admin, ['setup_groups' => []]))->post(route('term-dates.send-setup-reminder', $termDate));

    $driver = make_user(attributes: ['email' => 'ada@example.com']);
    app(EmailDispatcher::class)->send(null, collect([$driver]), fn (?User $user = null) => new VanDriverDatesChangedMail($user, collect([$termDate])));
    $driver->delete();

    work_email_queue();

    expect(sent_messages())->toBe(['setup@example.org', 'ada@example.com']);
});

test('reminders still in the queue are not queued again, and failed ones are', function () {
    config(['app.readererer_reminder_minutes' => 48 * 60]);
    Ensemble::factory()->create()->admins()->attach(make_user()->id);
    make_term_date();
    $lists = fn () => EmailLog::where('mailable_class', AttendanceListMail::class)->count();

    break_mail_server();
    $this->artisan('reminders:send')->assertSuccessful();
    $this->travel(16)->minutes();
    $this->artisan('reminders:send')->assertSuccessful();
    expect($lists())->toBe(1);

    work_email_queue();
    $this->artisan('reminders:send')->assertSuccessful();
    expect($lists())->toBe(2);
});

test('attendance changes are emailed once, and collected again only when their email reaches no one', function (bool $works) {
    config(['app.readererer_after_reminders' => 'follow_up', 'app.readererer_reminder_minutes' => 48 * 60]);
    $ensemble = Ensemble::factory()->create();
    $ensemble->admins()->attach(make_user()->id);
    $termDate = make_term_date();
    $followUps = app(AttendanceFollowUps::class);
    $logs = fn () => EmailLog::where('mailable_class', AttendanceChangedMail::class)->count();
    if (! $works) {
        break_mail_server();
    }

    $followUps->record($termDate, $ensemble, make_user(), AttendanceStatus::Unknown, AttendanceStatus::Attending);
    $followUps->send($termDate, $ensemble);
    $this->travel(16)->minutes();
    $followUps->send($termDate, $ensemble);
    expect($logs())->toBe(1);

    work_email_queue();
    $followUps->send($termDate, $ensemble);
    expect($logs())->toBe($works ? 1 : 2);
})->with([true, false]);

test('an address change link is refused once the address it was sent from has changed, even while queued', function () {
    $member = make_user(attributes: ['email' => 'old@example.com']);
    Notification::route('mail', 'new@example.com')->notify(new EmailChange($member, 'new@example.com'));
    $member->update(['email' => 'moderator-set@example.com']);

    work_email_queue();

    $body = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getTextBody();
    preg_match('#https?://\S+/email\S+signature=\w+#', $body, $link);
    $this->actingAs($member)->get($link[0]);
    expect($member->fresh()->email)->toBe('moderator-set@example.com');
});

test('the worker runs from the scheduler without starting a process, after everything else', function () {
    $event = collect(app(Schedule::class)->events())->last();

    expect($event->description)->toBe('send-queued-emails')
        ->and($event->command)->toBeNull()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(2);
});

test('the queue check fails once an email has waited over five minutes', function () {
    $check = fn () => collect(SystemChecks::all())->first(fn ($check) => str_starts_with($check[0], 'No email has been waiting'))[1];
    expect($check())->toBeTrue();

    queue_van_reminder();
    $this->travel(5)->minutes();
    expect($check())->toBeTrue();

    $this->travel(1)->minutes();
    expect($check())->toBeFalse();
});

test('a roster email about several dates survives the queue', function () {
    $member = make_user(attributes: ['email' => 'ada@example.com']);
    $dates = collect([make_term_date(), make_term_date()]);
    $dates[1]->updateQuietly(['name' => 'Christmas concert']);

    app(RosterAlerts::class)->together(fn () => $dates->each(
        fn (TermDate $date) => app(RosterAlerts::class)->add($date, collect([$member]), ['The setup group is now Group 2.'])
    ));

    expect(DB::table('jobs')->count())->toBe(1);
    work_email_queue();

    $log = EmailLog::latest('id')->first();
    expect(sent_messages())->toBe(['ada@example.com'])
        ->and($log->status)->toBe(EmailStatus::Sent);
    $this->actingAs(make_user(UserRole::Admin))->get(route('emails.show', $log->recipients()->sole()->view_uuid))
        ->assertSee($dates[0]->full_name)
        ->assertSee('Christmas concert')
        ->assertSee('The setup group is now Group 2.');
});
