<?php

namespace App\Observers;

use App\Mail\RosterChangedMail;
use App\Models\SetupGroup;
use App\Models\TermDate;
use App\Models\User;
use App\Services\EmailDispatcher;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Collection;

class TermDateObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(private EmailDispatcher $dispatcher) {}

    /** Alert everyone in the old and new setup groups when an upcoming date's group changes, and the old and new drivers when its driver does. */
    public function updated(TermDate $termDate): void
    {
        $groupChanged = $termDate->wasChanged('setup_group_id') && config('app.readererer_setup_groups');
        $driverChanged = $termDate->wasChanged('van_driver_id') && config('app.readererer_van_drivers');

        if (! $groupChanged && ! $driverChanged) {
            return;
        }

        if ($termDate->start_datetime === null || $termDate->start_datetime->isPast() || $termDate->term?->hidden) {
            return;
        }

        $termDate->load(['setup_group', 'van_driver']);

        $oldGroup = $groupChanged ? SetupGroup::withTrashed()->find(($termDate->getPrevious()['setup_group_id'] ?? null)) : null;
        $newGroup = $termDate->setup_group;
        $oldDriver = $driverChanged ? User::withTrashed()->find(($termDate->getPrevious()['van_driver_id'] ?? null)) : null;
        $newDriver = $termDate->van_driver;

        $changes = [];

        if ($groupChanged) {
            $changes[] = __('The setup group is now :new (was :old).', [
                'new' => $newGroup ? markdown_escape($newGroup->name) : __('unassigned'),
                'old' => $oldGroup ? markdown_escape($oldGroup->name) : __('unassigned'),
            ]);
        }

        if ($driverChanged) {
            $changes[] = __('The van driver is now :new (was :old).', [
                'new' => $newDriver ? markdown_escape($newDriver->name) : __('unassigned'),
                'old' => $oldDriver ? markdown_escape($oldDriver->name) : __('unassigned'),
            ]);
        }

        $recipients = $this->affectedUsers($groupChanged ? [$oldGroup, $newGroup] : [], $driverChanged ? [$oldDriver, $newDriver] : []);

        if ($recipients->isEmpty()) {
            return;
        }

        $this->dispatcher->send($termDate, $recipients, fn () => new RosterChangedMail($termDate, $changes));
    }

    /**
     * @param  array<int, ?SetupGroup>  $groups
     * @param  array<int, ?User>  $drivers
     * @return Collection<int, User>
     */
    private function affectedUsers(array $groups, array $drivers): Collection
    {
        $users = collect($drivers)->filter();

        foreach (array_filter($groups) as $group) {
            $users = $users->merge($group->members);

            if (config('app.readererer_van_drivers')) {
                $users = $users->merge($group->van_drivers);
            }
        }

        return $users
            ->filter(fn ($user) => filled($user->email))
            ->unique('id')
            ->values();
    }
}
