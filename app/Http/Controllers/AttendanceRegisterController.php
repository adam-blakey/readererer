<?php

namespace App\Http\Controllers;

use App\Enums\AttendanceStatus;
use App\Enums\RegisterStatus;
use App\Features\DueRegisters;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\RegisterEntry;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Laravel\Pennant\Feature;

class AttendanceRegisterController extends Controller
{
    public function index(Request $request): View
    {
        $past = $request->boolean('past');

        $term_dates = TermDate::with(['term', 'concert_ensembles', 'excluded_ensembles', 'register_entries', 'email_logs.recipients', 'setup_group.van_drivers', 'van_driver'])
            ->where('end_datetime', $past ? '<' : '>=', now())
            ->search($request->query('search'))
            ->orderBy('start_datetime', $past ? 'desc' : 'asc')
            ->paginate(per_page(15))->withQueryString();

        $ensembles = Ensemble::shown()->orderBy('name')
            ->get()
            ->filter(fn (Ensemble $ensemble) => Gate::allows('view', $ensemble))
            ->values();

        return view('attendances.registers', [
            'term_dates' => $term_dates,
            'ensembles' => $ensembles,
            'past' => $past,
            'registers_due' => Feature::active(DueRegisters::class) && ! $past ? TermDate::registersDueFor($request->user()) : collect(),
            'page_name' => __('Upcoming rehearsals'),
        ]);
    }

    public function show(Ensemble $ensemble, TermDate $termDate, Request $request): View
    {
        abort_unless($termDate->appliesToEnsemble($ensemble), 404);

        $sortby = $request->query('sortby') ?? 'first_name';
        $ensemble->setRelation('users', $ensemble->membersOn($termDate)->with('setup_groups')->get());
        $members = $this->sorted_members($ensemble, $sortby);
        $polled = $this->polled_attendances($ensemble, $termDate);

        return view('attendances.register', [
            'ensemble' => $ensemble,
            'term_date' => $termDate,
            'members' => $members,
            'entries' => $this->entries($ensemble, $termDate),
            'polled_statuses' => $polled->map(fn (?Attendance $attendance) => $attendance?->status ?? AttendanceStatus::Unknown),
            'polled_dep_names' => $polled->map(fn (?Attendance $attendance) => $attendance?->dep_name)->filter(),
            'instrument_families' => $this->instrument_families($ensemble),
            'sortby' => $sortby,
            'page_name' => $ensemble->name.': '.$termDate->date_label,
        ]);
    }

    public function store(Ensemble $ensemble, TermDate $termDate, Request $request): RedirectResponse
    {
        abort_unless($termDate->appliesToEnsemble($ensemble), 404);

        $validated = $request->validate([
            'status' => ['nullable', 'array'],
            'status.*' => ['integer', Rule::in(array_map(fn (RegisterStatus $status) => $status->value, RegisterStatus::cases()))],
            'notes' => ['nullable', 'array'],
            'notes.*' => ['nullable', 'string', 'max:255'],
        ]);

        $statuses = $validated['status'] ?? [];
        $notes = $validated['notes'] ?? [];
        $ensemble->setRelation('users', $ensemble->membersOn($termDate)->get());
        $member_ids = $this->members($ensemble)->pluck('id');

        foreach ($statuses as $user_id => $status) {
            $user_id = (int) $user_id;

            if (! $member_ids->contains($user_id)) {
                continue;
            }

            $status = RegisterStatus::from((int) $status);
            $note = trim($notes[$user_id] ?? '') ?: null;

            $keys = [
                'user_id' => $user_id,
                'term_date_id' => $termDate->id,
                'ensemble_id' => $ensemble->id,
            ];

            // No record for an unmarked, unannotated member, so an accidental entry can be undone.
            if ($status === RegisterStatus::Unmarked && $note === null) {
                RegisterEntry::where($keys)->delete();

                continue;
            }

            $entry = RegisterEntry::firstOrNew($keys);

            if ($entry->exists && $entry->status === $status && $entry->notes === $note) {
                continue;
            }

            $entry->fill(['status' => $status, 'notes' => $note, 'marked_by_user_id' => Auth::id()])->save();
        }

        return redirect()
            ->route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $termDate, 'sortby' => $request->query('sortby')])
            ->with('status', __('Register saved.'));
    }

    /** Members without an instrument family are still setting up their membership, so are left off, as on the poll. */
    private function members(Ensemble $ensemble): Collection
    {
        return $ensemble->users
            ->filter(fn ($user) => $user->pivot->instrument_family_id !== null)
            ->values();
    }

    private function sorted_members(Ensemble $ensemble, string $sortby): Collection
    {
        $members = $this->members($ensemble);

        if ($sortby === 'instrument_family') {
            $instrument_families = $this->instrument_families($ensemble);

            return $members
                ->sortBy(fn ($user) => [
                    $instrument_families->get($user->pivot->instrument_family_id)?->name ?? '',
                    $user->first_name,
                ])
                ->values();
        }

        if ($sortby === 'last_name') {
            return $members->sortBy('last_name')->values();
        }

        return $members->sortBy('first_name')->values();
    }

    private function instrument_families(Ensemble $ensemble): Collection
    {
        $ids = $ensemble->users->pluck('pivot.instrument_family_id')->filter()->unique();

        return InstrumentFamily::whereIn('id', $ids)->get()->keyBy('id');
    }

    private function entries(Ensemble $ensemble, TermDate $termDate): Collection
    {
        return RegisterEntry::where('ensemble_id', $ensemble->id)
            ->where('term_date_id', $termDate->id)
            ->get()
            ->keyBy('user_id');
    }

    private function polled_attendances(Ensemble $ensemble, TermDate $termDate): Collection
    {
        return $this->members($ensemble)
            ->load(['attendances' => fn ($query) => $query->where('term_date_id', $termDate->id)])
            ->mapWithKeys(fn (User $member) => [
                $member->id => $member->latestAttendanceFor($termDate, $ensemble),
            ]);
    }
}
