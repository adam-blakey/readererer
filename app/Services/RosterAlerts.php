<?php

namespace App\Services;

use App\Mail\RosterChangedMail;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Collection;

#[Scoped]
class RosterAlerts
{
    /** @var ?Collection<int, array{termDate: TermDate, changes: array<int, string>, recipients: Collection<int, User>}> null while alerts are sent straight away */
    private ?Collection $held = null;

    public function __construct(private EmailDispatcher $dispatcher) {}

    /**
     * Run a change to several dates, then send each person affected one email listing their dates rather than one per date.
     */
    public function together(callable $change): mixed
    {
        $this->held = collect();

        try {
            $result = $change();
            $held = $this->held;
        } finally {
            $this->held = null;
        }

        $this->send($held);

        return $result;
    }

    /**
     * @param  Collection<int, User>  $recipients
     * @param  array<int, string>  $changes  Human-readable descriptions of what changed.
     */
    public function add(TermDate $termDate, Collection $recipients, array $changes): void
    {
        $alert = compact('termDate', 'changes', 'recipients');

        $this->held ? $this->held->push($alert) : $this->send(collect([$alert]));
    }

    private function send(Collection $alerts): void
    {
        $alerts = $alerts
            ->reject(fn (array $alert) => $alert['termDate']->sendsNoEmails())
            ->sortBy(fn (array $alert) => $alert['termDate']->start_datetime);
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
}
