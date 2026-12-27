<?php

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Enums\UserRole;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Services\AttendanceFollowUps;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class AttendanceController extends Controller
{
    public function index(): View
    {
        $attendances = Attendance::latestUpdates()->search(request('search'))->paginate(per_page())->withQueryString();

        return view('attendances.index', [
            'attendances' => $attendances,
            'page_name' => __('Attendance updates'),
        ]);
    }

    public function poll(Ensemble $ensemble, Term $term, Request $request): View
    {
        $this->abortIfHidden($term);

        $term_dates = $term->term_dates
            ->load('concert_ensembles', 'excluded_ensembles')
            ->filter(fn (TermDate $term_date) => $term_date->appliesToEnsemble($ensemble))
            ->values()
            ->load(['setup_group.van_drivers', 'van_driver', 'location', 'term.location']);

        $ended = $term_dates->isNotEmpty() && $term_dates->every(fn (TermDate $term_date) => $term_date->end_datetime->isPast());

        if (config('app.readererer_hide_past_dates')) {
            $term_dates = $term_dates->reject(fn (TermDate $term_date) => $term_date->end_datetime->isPast())->values();
        }

        $members = $this->pollMembers($ensemble, $request->user(), $term_dates)
            ->load(['setup_groups', 'attendances' => fn ($query) => $query->whereIn('term_date_id', $term_dates->pluck('id'))]);

        return view('attendances.poll', [
            'ended' => $ended,
            'next_term' => $ended ? $this->nextTerm($term, $request->user()) : null,
            'members' => $members,
            'dates_outside_membership' => $this->datesOutsideMembership($members, $term_dates, $ensemble),
            'term' => $term,
            'term_dates' => $term_dates,
            'instrument_families' => InstrumentFamily::whereIn('id', $members->pluck('pivot.instrument_family_id'))->get()->keyBy('id'),
            'van_driver_ids' => config('app.readererer_van_drivers')
                ? $term_dates->mapWithKeys(fn (TermDate $term_date) => [$term_date->id => $term_date->inferred_van_driver?->id])
                : collect(),
            'page_name' => $ensemble->name.': '.$term->name,
            'ensemble' => $ensemble,
            'sortby' => $request->query('sortby') ?? 'first_name',
            'sortdir' => $request->query('sortdir') === 'desc' ? 'desc' : 'asc',
        ]);
    }

    /** Everyone in the ensemble for any of the dates, once each, with their latest membership as the pivot. */
    private function pollMembers(Ensemble $ensemble, User $user, Collection $term_dates): Collection
    {
        $members = $term_dates->isEmpty()
            ? $ensemble->users()
            : $ensemble->membersBetween($term_dates->min('start_datetime'), $term_dates->max('start_datetime'));

        return $members
            ->wherePivotNotNull('instrument_family_id')
            ->when($user->role === UserRole::Guest, fn ($query) => $query->whereKey($user->id))
            ->orderByPivot('starts_on', 'desc')
            ->with('memberships')
            ->get()
            ->unique('id')
            ->values();
    }

    /** @return array<int, array<int, int>> by member ID, the IDs of the dates they are not in the ensemble for */
    private function datesOutsideMembership(Collection $members, Collection $term_dates, Ensemble $ensemble): array
    {
        $days = $term_dates->mapWithKeys(fn (TermDate $term_date) => [$term_date->id => $term_date->start_datetime->toDateString()]);

        return $members->mapWithKeys(fn (User $member) => [
            $member->id => $days->reject(fn (string $day) => $member->isMemberOn($ensemble, $day))->keys()->all(),
        ])->all();
    }

    /** The upcoming term that starts soonest, for a poll whose dates have all passed. */
    private function nextTerm(Term $term, User $user): ?Term
    {
        return Term::whereKeyNot($term->id)
            ->whereHas('term_dates', fn ($query) => $query->where('end_datetime', '>=', now()))
            ->visibleTo($user)
            ->with('term_dates')
            ->get()
            ->sortBy('earliest_date')
            ->first();
    }

    /** The poll of a hidden term is only for moderators and above. */
    private function abortIfHidden(Term $term): void
    {
        abort_if($term->hidden && Auth::user()->cannot('viewAny', Term::class), 404);
    }

    public function poll_view(Request $request): RedirectResponse
    {
        $request->user()->putSetting('poll_own_view', $request->boolean('own'));

        return redirect()->back();
    }

    public function history(Ensemble $ensemble, Term $term, User $user): View
    {
        $this->abortIfHidden($term);
        abort_if(Auth::user()->cannot('viewAny', Attendance::class) && ! $user->ensembles->contains($ensemble), 404);

        $attendances = Attendance::with(['term_date', 'edit_user' => fn ($query) => $query->withTrashed()])
            ->where('user_id', $user->id)
            ->where('ensemble_id', $ensemble->id)
            ->whereRelation('term_date', 'term_id', $term->id)
            ->latest()
            ->latest('id')
            ->get();

        return view('attendances.history', [
            'attendances' => $attendances,
            'page_name' => __(':name: attendance history', ['name' => $user->name]),
        ]);
    }

    public function poll_store(Ensemble $ensemble, Term $term, Request $request, AttendanceFollowUps $followUps): RedirectResponse
    {
        $this->abortIfHidden($term);

        $term_dates = $term->term_dates->load('concert_ensembles', 'excluded_ensembles')->filter(fn (TermDate $term_date) => $term_date->appliesToEnsemble($ensemble))->keyBy('id');
        $members = $this->pollMembers($ensemble, $request->user(), $term_dates)->keyBy('id');
        $outside = $this->datesOutsideMembership($members, $term_dates, $ensemble);
        $changed = [];
        $replies = 0;
        $locked = 0;
        $refused = 0;

        if (config('app.readererer_depping')) {
            $request->validate(collect($request->keys())
                ->filter(fn (string $key) => preg_match('/^status-t\d+m\d+$/', $key) && $request->input($key) == AttendanceStatus::Depping->value)
                ->mapWithKeys(fn (string $key) => ['dep-'.substr($key, strlen('status-')) => ['nullable', 'string', 'max:255']])
                ->all());
        }

        foreach ($request->except('_token') as $key => $value) {
            $status = is_numeric($value) ? AttendanceStatus::tryFrom((int) $value) : null;

            if ($status === null
                || ($status === AttendanceStatus::Depping && ! config('app.readererer_depping'))
                || ! preg_match('/^status-t(\d+)m(\d+)$/', $key, $ids)
                || ! $term_dates->has((int) $ids[1])
                || ! $members->has((int) $ids[2])
                || in_array((int) $ids[1], $outside[(int) $ids[2]], true)) {
                continue;
            }

            if ($term_dates[(int) $ids[1]]->isLockedFor($request->user())) {
                $locked++;

                continue;
            }

            $term_date = $term_dates[(int) $ids[1]];
            $member = $members[(int) $ids[2]];
            $dep_name = $status === AttendanceStatus::Depping ? $request->input("dep-t{$ids[1]}m$ids[2]") : null;

            $latest = Attendance::where([
                'user_id' => $member->id,
                'term_date_id' => $term_date->id,
                'ensemble_id' => $ensemble->id,
            ])->latest()->latest('id')->first();

            if ($latest?->status === $status && $latest->dep_name === $dep_name) {
                continue;
            }

            if ($status === AttendanceStatus::Unknown && $latest && $latest->status !== AttendanceStatus::Unknown && ! config('app.readererer_allow_change_to_unknown')) {
                $refused++;

                continue;
            }

            if (AttendanceFollowUps::applies($term_date)) {
                $previous = ($latest?->status ?? AttendanceStatus::Unknown)->effective();

                if ($previous !== $status->effective()) {
                    $followUps->record($term_date, $ensemble, $member, $previous, $status);
                    $changed[$term_date->id] = $term_date;
                }
            }

            Attendance::create([
                'user_id' => $member->id,
                'term_date_id' => $term_date->id,
                'ensemble_id' => $ensemble->id,
                'status' => $status,
                'dep_name' => $dep_name,
                'edit_user_id' => Auth::id(),
                'edit_ip' => $request->ip(),
            ]);
            $replies++;
        }

        Log::info('Poll replies saved', ['ensemble_id' => $ensemble->id, 'term_id' => $term->id, 'replies' => $replies]);

        if ($locked) {
            Log::warning('Poll replies ignored because their dates are locked', ['ensemble_id' => $ensemble->id, 'term_id' => $term->id, 'replies' => $locked]);
        }

        if ($refused) {
            Log::warning('Poll replies ignored because changing to unknown is not allowed', ['ensemble_id' => $ensemble->id, 'term_id' => $term->id, 'replies' => $refused]);
        }

        foreach ($changed as $term_date) {
            $followUps->send($term_date, $ensemble);
        }

        return redirect()->route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term])
            ->with('status', __('Replies saved.'))
            ->with('warning', $locked ? trans_choice(':count reply was not saved because its date is closed.|:count replies were not saved because their dates are closed.', $locked) : null);
    }
}
