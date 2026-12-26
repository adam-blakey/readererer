<?php

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Mail\AttendanceChangedMail;
use App\Models\Ensemble;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/** Collects changed poll replies after the reminder time and emails each ensemble's admins about a date at most once every 15 minutes. */
class AttendanceFollowUps
{
    public const DEBOUNCE_MINUTES = 15;

    public function __construct(private EmailDispatcher $dispatcher) {}

    public static function applies(TermDate $termDate): bool
    {
        return config('app.readererer_after_reminders') === 'follow_up'
            && $termDate->isPastReminderTime()
            && $termDate->start_datetime->isFuture();
    }

    public function record(TermDate $termDate, Ensemble $ensemble, User $member, AttendanceStatus $from, AttendanceStatus $to): void
    {
        $this->updatePending($termDate, $ensemble, fn (array $pending) => $this->merge($pending, [
            $member->id => ['name' => $member->name, 'from' => $from->label(), 'to' => $to->label()],
        ]));
    }

    /** Sends the collected changes unless an email about this date went to the ensemble's admins in the last 15 minutes. */
    public function send(TermDate $termDate, Ensemble $ensemble): void
    {
        $changes = Cache::lock($this->key('lock', $termDate, $ensemble), 10)->block(5, function () use ($termDate, $ensemble) {
            if (! Cache::get($this->key('pending', $termDate, $ensemble)) || Cache::has($this->key('sent', $termDate, $ensemble))) {
                return [];
            }

            Cache::put($this->key('sent', $termDate, $ensemble), true, now()->addMinutes(self::DEBOUNCE_MINUTES));

            return Cache::pull($this->key('pending', $termDate, $ensemble));
        });

        $recipients = $ensemble->admins->filter(fn (User $admin) => filled($admin->email))->values();

        if ($changes && $recipients->isNotEmpty() && ! $ensemble->getsNoEmails() && self::applies($termDate)) {
            $log = $this->dispatcher->send($termDate, $recipients, fn () => new AttendanceChangedMail($termDate, $ensemble, array_values($changes)));

            if ($log && ! $log->wasDelivered()) {
                $this->updatePending($termDate, $ensemble, fn (array $pending) => $this->merge($changes, $pending));
            }
        }
    }

    private function updatePending(TermDate $termDate, Ensemble $ensemble, callable $update): void
    {
        Cache::lock($this->key('lock', $termDate, $ensemble), 10)->block(5, function () use ($termDate, $ensemble, $update) {
            $key = $this->key('pending', $termDate, $ensemble);

            Cache::put($key, $update(Cache::get($key, [])), $termDate->start_datetime);
        });
    }

    /** Each member's change from where the older one began to where the newer one ends, dropped if those are the same. */
    private function merge(array $older, array $newer): array
    {
        foreach ($newer as $memberId => $change) {
            $older[$memberId] = [...$change, 'from' => $older[$memberId]['from'] ?? $change['from']];
        }

        return array_filter($older, fn (array $change) => $change['from'] !== $change['to']);
    }

    private function key(string $kind, TermDate $termDate, Ensemble $ensemble): string
    {
        return "attendance-follow-up-{$kind}:{$ensemble->id}:{$termDate->id}";
    }
}
