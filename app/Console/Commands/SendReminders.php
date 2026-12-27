<?php

namespace App\Console\Commands;

use App\Contracts\EmailSender;
use App\Enums\EmailStatus;
use App\Mail\AttendanceListMail;
use App\Mail\SetupReminderMail;
use App\Mail\TestReminderMail;
use App\Mail\VanDriverReminderMail;
use App\Models\EmailLog;
use App\Models\TermDate;
use App\Models\User;
use App\Services\AttendanceFollowUps;
use App\Services\EmailDispatcher;
use App\Services\HeldRosterChanges;
use App\Services\RosterAlerts;
use App\Services\VanDriverRota;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendReminders extends Command
{
    public const string TEST_REMINDER = 'test_reminder';

    public const string TEST_REMINDER_RESULT = 'test_reminder_result';

    private const int MAX_ATTEMPTS = 3;

    private const int RETRY_MINUTES = 15;

    protected $signature = 'reminders:send';

    protected $description = 'Send the attendance list, setup and van driver reminders, and held-back attendance changes, for dates whose reminder time has come, and held-back roster changes';

    public function handle(EmailDispatcher $dispatcher, EmailSender $sender, AttendanceFollowUps $followUps, HeldRosterChanges $held, RosterAlerts $alerts, VanDriverRota $rota): int
    {
        $this->sendTestReminder($sender);
        $this->sendRosterChanges($held, $alerts, $rota);

        $minutes = max(TermDate::reminderMinutes(false), TermDate::reminderMinutes(true));

        if ($minutes <= 0) {
            return self::SUCCESS;
        }

        $termDates = TermDate::with('email_logs.recipients')
            ->inShownTerm()
            // The roster reminders' time the day before can be up to two days ahead of the start.
            ->whereBetween('start_datetime', [now(), now()->addMinutes(max($minutes, 2 * 24 * 60))])
            ->get()
            ->filter(fn (TermDate $termDate) => $termDate->isPastReminderTime() || $termDate->rosterRemindersDueAt()?->isPast())
            ->reject->sendsNoEmails();

        foreach ($termDates as $termDate) {
            try {
                $this->sendFor($termDate, $dispatcher);

                foreach ($termDate->notifiedEnsembles() as $ensemble) {
                    $followUps->send($termDate, $ensemble);
                }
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

    private function sendRosterChanges(HeldRosterChanges $held, RosterAlerts $alerts, VanDriverRota $rota): void
    {
        $changes = $held->release();

        if ($changes['dates'] ?? []) {
            rescue(fn () => $alerts->send($changes['dates']), fn () => $held->hold($changes['changed_ids'], dates: $changes['dates']));
        }

        if ($changes['drivers'] ?? []) {
            rescue(fn () => $rota->send($changes['drivers']), fn () => $held->hold($changes['changed_ids'], drivers: $changes['drivers']));
        }
    }

    private function sendFor(TermDate $termDate, EmailDispatcher $dispatcher): void
    {
        $dueAt = fn (string $mailable) => $mailable === AttendanceListMail::class ? $termDate->remindersDueAt() : $termDate->rosterRemindersDueAt();

        // A log without an ensemble covers every ensemble, as attendance lists before they were split did.
        $attempts = fn (string $mailable, ?int $ensembleId) => $termDate->email_logs
            ->where('mailable_class', $mailable)
            ->where('created_at', '>=', $dueAt($mailable))
            ->filter(fn (EmailLog $log) => in_array($log->mailable_args['ensemble_id'] ?? null, [null, $ensembleId], true));

        $due = function (string $mailable, ?int $ensembleId = null) use ($attempts, $dueAt): bool {
            $attempts = $attempts($mailable, $ensembleId);

            return $dueAt($mailable)->isPast()
                && ! $attempts->contains->wasDelivered()
                && ! $attempts->contains('status', EmailStatus::Pending)
                && $attempts->count() < self::MAX_ATTEMPTS
                && ! $attempts->contains(fn ($log) => $log->created_at->gt(now()->subMinutes(self::RETRY_MINUTES)));
        };

        $send = function (string $mailable, callable $send, ?int $ensembleId = null) use ($termDate, $attempts): void {
            $send();

            if ($attempts($mailable, $ensembleId)->count() + 1 === self::MAX_ATTEMPTS) {
                Log::error('Reminder email failed repeatedly and will not be retried.', ['term_date_id' => $termDate->id, 'mailable' => $mailable, 'ensemble_id' => $ensembleId]);
            }
        };

        foreach ($termDate->notifiedEnsembles() as $ensemble) {
            if ($due(AttendanceListMail::class, $ensemble->id) && ($recipients = $termDate->attendanceListRecipients($ensemble))->isNotEmpty()) {
                $send(AttendanceListMail::class, fn () => $dispatcher->send($termDate, $recipients, fn (?User $recipient = null) => new AttendanceListMail($termDate, $ensemble, $recipient), ['ensemble_id' => $ensemble->id]), $ensemble->id);
            }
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
