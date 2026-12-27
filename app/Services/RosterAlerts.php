<?php

namespace App\Services;

use App\Features\DelayedRosterEmails;
use App\Mail\RosterChangedMail;
use App\Models\SetupGroup;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;
use Laravel\Pennant\Feature;

#[Scoped]
class RosterAlerts
{
    /** @var ?array<int, array{setup_group_id: ?int, van_driver_id: ?int}> null while each change is dealt with by itself */
    private ?array $collected = null;

    public function __construct(private readonly EmailDispatcher $dispatcher, private readonly HeldRosterChanges $held) {}

    /**
     * Run a change to several dates, then send each person affected one email listing their dates rather than one per date.
     */
    public function together(callable $change): mixed
    {
        $this->collected = [];

        try {
            $result = $change();
            $collected = $this->collected;
        } finally {
            $this->collected = null;
        }

        $this->sendOrHold($collected);

        return $result;
    }

    /** @param  array{setup_group_id: ?int, van_driver_id: ?int}  $old  The date's setup group and van driver before the change. */
    public function add(TermDate $termDate, array $old): void
    {
        if ($this->collected === null) {
            $this->sendOrHold([$termDate->id => $old]);
        } else {
            $this->collected += [$termDate->id => $old];
        }
    }

    /**
     * Email everyone in the old and new setup groups of each date whose group differs from its old one, and the old and new drivers of each whose driver does.
     *
     * @param  array<int, array{setup_group_id: ?int, van_driver_id: ?int}>  $old  By date ID.
     */
    public function send(array $old): void
    {
        $alerts = TermDate::with('setup_group', 'van_driver')
            ->inShownTerm()
            ->where('start_datetime', '>', now())
            ->orderBy('start_datetime')
            ->findMany(array_keys($old))
            ->reject->sendsNoEmails()
            ->toBase()
            ->map(fn (TermDate $termDate) => $this->alert($termDate, $old[$termDate->id]))
            ->filter(fn (array $alert) => $alert['changes'] !== []);
        $recipients = $alerts->flatMap(fn (array $alert) => $alert['recipients'])->unique('id')->values();

        if ($recipients->isEmpty()) {
            return;
        }

        $this->dispatcher->send(
            $alerts->count() === 1 ? $alerts->first()['termDate'] : null,
            $recipients,
            fn (?User $recipient = null) => new RosterChangedMail($alerts
                ->filter(fn (array $alert) => ! $recipient || $alert['recipients']->contains('id', $recipient->id))
                ->map(fn (array $alert) => ['termDate' => $alert['termDate'], 'changes' => $alert['changes']])
                ->values()),
        );
    }

    private function sendOrHold(array $old): void
    {
        if ($old !== [] && Feature::active(DelayedRosterEmails::class)) {
            $this->held->hold(array_keys($old), dates: $old);
        } else {
            $this->send($old);
        }
    }

    /** @return array{termDate: TermDate, changes: array<int, string>, recipients: Collection<int, User>} */
    private function alert(TermDate $termDate, array $old): array
    {
        $changes = [];
        $recipients = collect();

        if (config('app.readererer_setup_groups') && $old['setup_group_id'] != $termDate->setup_group_id) {
            $oldGroup = SetupGroup::withTrashed()->find($old['setup_group_id']);
            $newGroup = $termDate->setup_group;

            $changes[] = __('The setup group is now :new (was :old).', [
                'new' => $newGroup ? markdown_escape($newGroup->name) : __('unassigned'),
                'old' => $oldGroup ? markdown_escape($oldGroup->name) : __('unassigned'),
            ]);

            foreach (array_filter([$oldGroup, $newGroup]) as $group) {
                $recipients = $recipients->merge($group->members)->merge(config('app.readererer_van_drivers') ? $group->van_drivers : []);
            }
        }

        if (config('app.readererer_van_drivers') && $old['van_driver_id'] != $termDate->van_driver_id) {
            $oldDriver = User::withTrashed()->find($old['van_driver_id']);
            $newDriver = $termDate->van_driver;

            $changes[] = __('The van driver is now :new (was :old).', [
                'new' => $newDriver ? markdown_escape($newDriver->name) : __('unassigned'),
                'old' => $oldDriver ? markdown_escape($oldDriver->name) : __('unassigned'),
            ]);

            $recipients = $recipients->push($oldDriver, $newDriver);
        }

        return [
            'termDate' => $termDate,
            'changes' => $changes,
            'recipients' => $recipients->filter(fn (?User $user) => filled($user?->email))->unique('id')->values(),
        ];
    }
}
