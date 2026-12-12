<?php

namespace App\Console\Commands;

use App\Contracts\EmailSender;
use App\Mail\AttendanceListMail;
use App\Mail\SetupReminderMail;
use App\Mail\TestReminderMail;
use App\Mail\VanDriverReminderMail;
use App\Models\TermDate;
use App\Models\User;
use App\Services\EmailDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendReminders extends Command
{
    public const TEST_REMINDER = 'test_reminder';

    public const TEST_REMINDER_RESULT = 'test_reminder_result';

    private const MAX_ATTEMPTS = 3;

    private const RETRY_MINUTES = 15;

    protected $signature = 'reminders:send';

    protected $description = 'Send the attendance list and setup and van driver reminders for dates whose reminder time has come';

    public function handle(EmailDispatcher $dispatcher, EmailSender $sender): int
    {
        $this->sendTestReminder($sender);

        $minutes = max((int) config('app.readererer_reminder_minutes'), (int) config('app.readererer_concert_reminder_minutes'));

        if ($minutes <= 0) {
            return self::SUCCESS;
        }

        $termDates = TermDate::with('email_logs.recipients')
            ->whereBetween('start_datetime', [now(), now()->addMinutes($minutes)])
            ->get()
            ->filter->isPastReminderTime()
            ->reject->sendsNoEmails();

        foreach ($termDates as $termDate) {
            try {
                $this->sendFor($termDate, $dispatcher);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return self::SUCCESS;
    }

    private function sendTestReminder(EmailSender $sender): void
    {
        $test = Cache::get(self::TEST_REMINDER);

        if (! $test || Carbon::parse($test['at'])->isFuture()) {
            return;
        }

        Cache::forget(self::TEST_REMINDER);
        $sent = false;

        try {
            $sender->send((new User)->forceFill(['email' => $test['email']]), new TestReminderMail(Carbon::parse($test['at'])->timezone(config('app.timezone'))));
            $sent = true;
        } catch (Throwable $exception) {
            report($exception);
        }

        Cache::forever(self::TEST_REMINDER_RESULT, ['at' => now()->toIso8601String(), 'email' => $test['email'], 'sent' => $sent]);
    }

    private function sendFor(TermDate $termDate, EmailDispatcher $dispatcher): void
    {
        $logs = $termDate->email_logs->where('created_at', '>=', $termDate->remindersDueAt());
        $sent = $logs->filter->wasDelivered()->pluck('mailable_class');

        $due = function (string $mailable) use ($logs, $sent): bool {
            if ($sent->contains($mailable)) {
                return false;
            }

            $attempts = $logs->where('mailable_class', $mailable);

            return $attempts->count() < self::MAX_ATTEMPTS
                && ! $attempts->contains(fn ($log) => $log->created_at->gt(now()->subMinutes(self::RETRY_MINUTES)));
        };

        $send = function (string $mailable, callable $send) use ($termDate, $logs): void {
            $send();

            if ($logs->where('mailable_class', $mailable)->count() + 1 === self::MAX_ATTEMPTS) {
                Log::error('Reminder email failed repeatedly and will not be retried.', ['term_date_id' => $termDate->id, 'mailable' => $mailable]);
            }
        };

        if ($due(AttendanceListMail::class) && ($recipients = $termDate->attendanceListRecipients())->isNotEmpty()) {
            $send(AttendanceListMail::class, fn () => $dispatcher->send($termDate, $recipients, fn (?User $recipient = null) => new AttendanceListMail($termDate, $recipient)));
        }

        if (config('app.readererer_setup_groups') && $due(SetupReminderMail::class)
            && ($recipients = $termDate->setupReminderRecipients())->isNotEmpty()) {
            $send(SetupReminderMail::class, fn () => $dispatcher->send($termDate, $recipients, fn () => new SetupReminderMail($termDate, $termDate->setup_group)));
        }

        $driver = config('app.readererer_van_drivers') ? $termDate->inferred_van_driver : null;

        if (filled($driver?->email) && $due(VanDriverReminderMail::class)) {
            $send(VanDriverReminderMail::class, fn () => $dispatcher->send($termDate, collect([$driver]), fn () => new VanDriverReminderMail($termDate, $driver)));
        }
    }
}
