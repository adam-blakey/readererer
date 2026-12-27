<?php

namespace App\Services;

use App\Features\DelayedRosterEmails;
use App\Models\TermDate;
use Illuminate\Support\Facades\Cache;
use Laravel\Pennant\Feature;

/** Keeps what the roster was before the first change nobody has been emailed about, until it has not changed for the wait set on the settings page. */
class HeldRosterChanges
{
    private const string KEY = 'held-roster-changes';

    /**
     * What is already held is older, so it is kept over what is passed.
     *
     * @param  array<int, int>  $changedIds  The IDs of the dates that changed.
     * @param  array<int, array{setup_group_id: ?int, van_driver_id: ?int}>  $dates  For RosterAlerts::send().
     * @param  ?array<int, int>  $drivers  For VanDriverRota::send().
     */
    public function hold(array $changedIds, array $dates = [], ?array $drivers = null): void
    {
        $this->locked(function () use ($changedIds, $dates, $drivers) {
            $held = Cache::get(self::KEY);

            Cache::forever(self::KEY, [
                'changed_at' => now()->timestamp,
                'changed_ids' => array_unique([...$held['changed_ids'] ?? [], ...$changedIds]),
                'dates' => ($held['dates'] ?? []) + $dates,
                'drivers' => $held['drivers'] ?? $drivers,
            ]);
        });
    }

    /** @return ?array{changed_ids: array, dates: array, drivers: ?array} null while there is nothing to send yet */
    public function release(): ?array
    {
        return $this->locked(function () {
            $held = Cache::get(self::KEY);

            return $held && $this->isDue($held) ? Cache::pull(self::KEY) : null;
        });
    }

    private function isDue(array $held): bool
    {
        return $held['changed_at'] <= now()->subMinutes((int) config('app.readererer_roster_email_wait_minutes'))->timestamp
            || ! Feature::active(DelayedRosterEmails::class)
            || TermDate::withTrashed()->whereKey($held['changed_ids'])->whereBetween('start_datetime', [now(), now()->addHour()])->exists();
    }

    private function locked(callable $callback): mixed
    {
        return Cache::lock(self::KEY.'-lock', 10)->block(5, $callback);
    }
}
