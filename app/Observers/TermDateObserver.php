<?php

namespace App\Observers;

use App\Models\TermDate;
use App\Services\RosterAlerts;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Arr;

class TermDateObserver implements ShouldHandleEventsAfterCommit
{
    private const array ROSTER = ['setup_group_id', 'van_driver_id'];

    public function __construct(private readonly RosterAlerts $alerts) {}

    public function updated(TermDate $termDate): void
    {
        if (! $termDate->wasChanged(self::ROSTER) || $termDate->start_datetime === null || $termDate->start_datetime->isPast() || $termDate->term?->hidden) {
            return;
        }

        $this->alerts->add($termDate, Arr::mapWithKeys(self::ROSTER, fn (string $field) => [
            $field => $termDate->wasChanged($field) ? $termDate->getPrevious()[$field] ?? null : $termDate->$field,
        ]));
    }
}
