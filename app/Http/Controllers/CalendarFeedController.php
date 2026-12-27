<?php

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\TermDate;
use App\Models\User;
use App\Support\ICalendar;
use App\Support\UnreadableDate;
use Closure;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;

/** Calendar subscriptions, opened by calendar apps through a secret link rather than a login (see calendar_feed_url()). */
class CalendarFeedController extends Controller
{
    public function __invoke(string $token): Response
    {
        $user = User::where('calendar_token', $token)->firstOrFail();

        if ($user->role === UserRole::Ensemble) {
            return $this->ensemble($user->ensembles()->firstOrFail());
        }

        return $this->user($user);
    }

    private function ensemble(Ensemble $ensemble): Response
    {

        $events = $this->dates(null)
            ->filter->appliesToEnsemble($ensemble)
            ->flatMap(fn (TermDate $termDate) => $this->events($termDate, $ensemble, fn (string $title) => $title));

        return $this->calendar(__(':app: :name', ['app' => config('app.name'), 'name' => $ensemble->name]), $events);
    }

    /** Every date of the user's ensembles, each title starting with their reply. */
    private function user(User $user): Response
    {
        $ensembles = $user->ensembles()->shown()->get();
        $dates = $this->dates($user);

        $events = $ensembles->flatMap(fn (Ensemble $ensemble) => $dates
            ->filter(fn (TermDate $termDate) => $termDate->appliesToEnsemble($ensemble) && $user->isMemberOn($ensemble, $termDate->start_datetime->toDateString()))
            ->flatMap(function (TermDate $termDate) use ($user, $ensemble, $ensembles) {
                $status = ($user->latestAttendanceFor($termDate, $ensemble)?->status ?? AttendanceStatus::Unknown)->effective();
                $reply = $status === AttendanceStatus::Unknown ? __('No reply') : $status->label();
                $namesEnsemble = $ensembles->count() > 1 && ($termDate->custom_name !== null || ! $termDate->is_concert);

                return $this->events($termDate, $ensemble, fn (string $title) => __(':reply: :title', [
                    'reply' => $reply,
                    'title' => $namesEnsemble ? __(':title (:ensemble)', ['title' => $title, 'ensemble' => $ensemble->short_label]) : $title,
                ]));
            }));

        return $this->calendar(__(':app: :name', ['app' => config('app.name'), 'name' => $user->name]), $events);
    }

    private function dates(?User $user): Collection
    {
        return TermDate::with(['term.location', 'location', 'dress_code', 'concert_ensembles', 'excluded_ensembles', 'setup_group'])
            ->whereHas('term', fn ($query) => $query->visibleTo($user))
            // shortcut: dates over a year old are left out to keep the feed small; calendars keep what they already fetched.
            ->where('end_datetime', '>=', now()->subYear())
            ->orderBy('start_datetime')
            ->get()
            ->reject(fn (TermDate $termDate) => $termDate->start_datetime instanceof UnreadableDate || $termDate->end_datetime instanceof UnreadableDate);
    }

    /** The date itself, plus its arrival and the rehearsal before it when it has them. */
    private function events(TermDate $termDate, Ensemble $ensemble, Closure $summary): array
    {
        $title = $termDate->custom_name ?? ($termDate->is_concert ? $termDate->concert_label : $termDate->rehearsal_type_label);
        $uid = "term-date-{$termDate->id}-ensemble-{$ensemble->id}";
        $location = $termDate->inferred_location;
        $details = [
            'description' => $this->description($termDate, $ensemble),
            'location' => collect([$location?->name, $location?->address])->filter()->implode(', '),
            'url' => route('term-dates.show', $termDate),
        ];

        $events = [$details + [
            'uid' => $uid,
            'summary' => $summary($title),
            'start' => $termDate->start_datetime,
            'end' => $termDate->end_datetime,
            'all_day' => $termDate->time_tbc,
        ]];

        $at = fn (?string $time) => $time ? rescue(fn () => $termDate->start_datetime->copy()->setTimeFromTimeString($time), null, false) : null;

        if ($arrival = $at($termDate->arrival_time)) {
            $events[] = $details + [
                'uid' => $uid.'-arrival',
                'summary' => $summary(__('Arrival for :date', ['date' => $title])),
                'start' => $arrival,
                'end' => $arrival,
            ];
        }

        if ($rehearsal = $at($termDate->rehearsal_start_time)) {
            $events[] = $details + [
                'uid' => $uid.'-rehearsal',
                'summary' => $summary(__('Rehearsal before :date', ['date' => $title])),
                'start' => $rehearsal,
                'end' => $at($termDate->rehearsal_end_time) ?? $rehearsal->copy()->max($termDate->start_datetime),
            ];
        }

        return $events;
    }

    private function description(TermDate $termDate, Ensemble $ensemble): string
    {
        return collect([
            $termDate->custom_name ? $termDate->schedule_label : null,
            $termDate->arrival_time ? __('Arrival: :time', ['time' => display_time($termDate->arrival_time)]) : null,
            $termDate->rehearsal_label ? __('Rehearsal: :time', ['time' => $termDate->rehearsal_label]) : null,
            $termDate->dress_code ? __('Dress code: :name', ['name' => $termDate->dress_code->name]) : null,
            config('app.readererer_setup_groups') && $termDate->setup_group ? __('Setup group: :name', ['name' => $termDate->setup_group->name]) : null,
            filled($termDate->concert_order) ? __('Concert order:')."\n".$termDate->concert_order : null,
            $termDate->description,
            route('term-dates.show', $termDate),
            __('Update your reply: :url', ['url' => route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $termDate->term]).'#date-'.$termDate->id]),
        ])->filter(fn (?string $line) => filled($line))->implode("\n\n");
    }

    private function calendar(string $name, iterable $events): Response
    {
        return response(ICalendar::render($name, $events), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="calendar.ics"',
        ]);
    }
}
