<?php

namespace App\Http\Controllers;

use App\Features\SeatingChecks;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\TermDate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Laravel\Pennant\Feature;

class SeatingPlanController extends Controller
{
    public function show(Ensemble $ensemble): View
    {
        $ensemble->load('users');

        $users = $ensemble->users->sortBy([
            ['pivot.seat_column', 'asc'],
            ['pivot.seat_row', 'asc'],
        ]);

        $instrumentIds = $users->pluck('pivot.instrument_family_id')->filter()->unique();
        $instruments = InstrumentFamily::whereIn('id', $instrumentIds)->get()->keyBy('id');

        $users->each(function ($user) use ($instruments) {
            $instrument = $user->pivot->instrument_family_id
                ? $instruments->get($user->pivot->instrument_family_id)
                : null;
            $user->instrument_name = $instrument?->name;
            $user->instrument_color = $instrument?->color;
            $user->original_seat_row = $user->pivot->seat_row;
            $user->original_seat_column = $user->pivot->seat_column;
        });

        $groupedUsers = $users->groupBy(
            fn ($user) => is_seat_row($user->pivot->seat_row) ? $user->pivot->seat_row : 'unassigned'
        );

        $rows = seat_rows($groupedUsers->keys());
        $rows[] = $rows ? str_increment(end($rows)) : 'A';
        $finalGroupedUsers = collect($rows)->mapWithKeys(fn ($row) => [$row => $groupedUsers->get($row, new Collection)]);

        $unassignedUsers = $groupedUsers->get('unassigned', new Collection)
            ->sortBy('name')
            ->groupBy(fn ($user) => $user->instrument_name ?? __('No instrument'))
            ->sortKeys();

        $termDatesForEnsemble = TermDate::with('concert_ensembles', 'excluded_ensembles')->forEnsembles([$ensemble->id]);

        $upcomingTermDates = (clone $termDatesForEnsemble)
            ->where('start_datetime', '>=', now())
            ->orderBy('start_datetime')
            ->get();

        $pastTermDates = (clone $termDatesForEnsemble)
            ->where('start_datetime', '<', now())
            ->orderByDesc('start_datetime')
            ->get();

        return view('ensembles.seating-plan', [
            'ensemble' => $ensemble,
            'seat_problems' => Feature::active(SeatingChecks::class) && $ensemble->hasSeatProblems() ? $ensemble->seatProblems() : null,
            'grouped_users' => $finalGroupedUsers,
            'unassigned_users' => $unassignedUsers,
            'upcoming_term_dates' => $upcomingTermDates,
            'past_term_dates' => $pastTermDates,
            'page_name' => __('Ensembles'),
            'page_subname' => __(':name seating plan', ['name' => $ensemble->name]),
        ]);
    }

    public function update(Request $request, Ensemble $ensemble): RedirectResponse
    {
        $request->validate(['seating_plan' => ['required', 'json']]);
        $validated = Validator::make([
            'rows' => json_decode($request->input('seating_plan'), true),
            'row_names' => $request->input('row_names'),
        ], [
            'rows' => ['required', 'array'],
            'rows.*' => ['array'],
            'rows.*.*.id' => ['required', 'integer', Rule::exists('user_ensemble', 'user_id')->where('ensemble_id', $ensemble->id)],
            'rows.*.*.column' => ['nullable', 'integer', 'min:1'],
            'row_names' => ['nullable', 'array'],
            'row_names.*' => ['nullable', 'string', 'max:50'],
        ])->after(function ($validator) {
            $data = $validator->getData();
            foreach (array_keys(Arr::wrap($data['rows'])) as $row) {
                if ($row !== 'unassigned' && ! is_seat_row($row)) {
                    $validator->errors()->add('seating_plan', __('The seating plan has a row that is not named with capital letters.'));
                }
            }
            $seats = [];
            foreach (Arr::wrap($data['rows']) as $row => $entries) {
                foreach (Arr::wrap($entries) as $entry) {
                    $column = is_array($entry) ? ($entry['column'] ?? null) : null;
                    if (($row === 'unassigned') !== ($column === null)) {
                        $validator->errors()->add('seating_plan', __('Every seat needs both a row and a column.'));
                    } elseif ($row !== 'unassigned') {
                        if (in_array($seat = $row.$column, $seats, true)) {
                            $validator->errors()->add('seating_plan', __('More than one member is in seat :seat.', ['seat' => $seat]));
                        }
                        $seats[] = $seat;
                    }
                }
            }
            foreach (array_keys(Arr::wrap($data['row_names'])) as $row) {
                if (! is_seat_row($row)) {
                    $validator->errors()->add('row_names', __('The seating plan has a row that is not named with capital letters.'));
                }
            }
        })->validate();
        $seatingPlan = $validated['rows'];
        $rowNames = $validated['row_names'] ?? [];

        DB::transaction(function () use ($seatingPlan, $rowNames, $ensemble) {
            $ensemble->seat_row_names = array_filter($rowNames, filled(...)) ?: null;
            $ensemble->save();

            $members = $ensemble->users->keyBy('id');

            foreach ($seatingPlan as $row => $users) {
                foreach ($users as $user) {
                    $members->get($user['id'])?->pivot->update([
                        'seat_row' => $row === 'unassigned' ? null : $row,
                        'seat_column' => $row === 'unassigned' ? null : $user['column'],
                    ]);
                }
            }
        });

        return to_route('ensembles.seating-plan.show', $ensemble)->with('status', __('Seating plan saved.'));
    }

    public function download(Ensemble $ensemble, ?TermDate $termDate = null): Response
    {
        abort_if($termDate && ! $termDate->appliesToEnsemble($ensemble), 404);

        return $ensemble->seatingPlanPdf($termDate)->stream();
    }
}
