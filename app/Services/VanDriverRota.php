<?php

namespace App\Services;

use App\Features\DelayedRosterEmails;
use App\Mail\VanDriverDatesChangedMail;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Pennant\Feature;

class VanDriverRota
{
    public function __construct(private readonly EmailDispatcher $dispatcher, private readonly HeldRosterChanges $held) {}

    /**
     * Run a change, then send one email to each driver whose rota-inferred dates it moved, listing their next three dates.
     * Dates with an assigned driver are left to TermDateObserver.
     */
    public function notifyingChanges(callable $change): mixed
    {
        if (! self::isUsed()) {
            return $change();
        }

        $before = $this->inferredDriverIds($this->upcoming());
        $result = $change();

        if (! Feature::active(DelayedRosterEmails::class)) {
            $this->send($before);
        } elseif ($moved = $this->movedDrivers($before, $this->inferredDriverIds($this->upcoming()))) {
            $this->held->hold(array_keys($moved), drivers: $before);
        }

        return $result;
    }

    /** @param  array<int, int>  $before  The inferred driver IDs by date ID before the change. */
    public function send(array $before): void
    {
        if (! self::isUsed()) {
            return;
        }

        // A date that has started since is no longer upcoming, but its driver has not changed.
        $started = TermDate::withTrashed()->whereKey(array_keys($before))->where('start_datetime', '<=', now())->pluck('id', 'id')->all();
        $upcoming = $this->upcoming();
        $moved = $this->movedDrivers(array_diff_key($before, $started), $this->inferredDriverIds($upcoming));

        $recipients = User::findMany(collect($moved)->flatten()->filter()->unique())
            ->filter(fn (User $driver) => filled($driver->email))
            ->values();

        if ($recipients->isNotEmpty()) {
            $this->dispatcher->send(null, $recipients, fn (?User $driver = null) => new VanDriverDatesChangedMail(
                $driver,
                $upcoming->where('driver_id', $driver?->id ?? 0)->take(3)->pluck('date'),
            ));
        }
    }

    private static function isUsed(): bool
    {
        return config('app.readererer_van_drivers') && config('app.readererer_setup_groups');
    }

    /** @return array<int, array{?int, ?int}> the old and new driver IDs by date ID, for the dates whose driver differs */
    private function movedDrivers(array $before, array $after): array
    {
        return collect($before + $after)
            ->map(fn (int $driverId, int $dateId) => [$before[$dateId] ?? null, $after[$dateId] ?? null])
            ->reject(fn (array $drivers) => $drivers[0] === $drivers[1])
            ->all();
    }

    /** @return Collection<int, array{date: TermDate, driver_id: ?int}> */
    private function upcoming(): Collection
    {
        return TermDate::with(['van_driver', 'setup_group.van_drivers'])
            ->inShownTerm()
            ->where('start_datetime', '>', now())
            ->orderBy('start_datetime')
            ->get()
            ->map(fn (TermDate $termDate) => ['date' => $termDate, 'driver_id' => $termDate->inferred_van_driver?->id]);
    }

    /** @return array<int, int> driver IDs by date ID, for the dates with no assigned driver */
    private function inferredDriverIds(Collection $upcoming): array
    {
        return $upcoming
            ->filter(fn (array $row) => $row['date']->van_driver_id === null && $row['driver_id'] !== null)
            ->mapWithKeys(fn (array $row) => [$row['date']->id => $row['driver_id']])
            ->all();
    }
}
