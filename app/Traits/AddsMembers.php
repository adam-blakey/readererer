<?php

namespace App\Traits;

use App\Features\MembershipDates;
use App\Models\Ensemble;
use App\Models\User;
use App\Models\UserEnsemble;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

trait AddsMembers
{
    private function membershipRules(): array
    {
        return [
            'instrument_family_id' => 'required|exists:instrument_families,id',
            'seat_row' => ['nullable', 'regex:/^[A-Z]{1,10}$/'],
            'seat_column' => ['nullable', 'integer', 'min:1'],
            'starts_on' => ['nullable', 'date'],
        ];
    }

    private function addMembership(int $user_id, Ensemble $ensemble, array $validated): RedirectResponse
    {
        // Without the lock, two requests at once, such as a double click, both find no membership and both add one.
        return Cache::lock("add-membership|{$user_id}|{$ensemble->id}", 10)->block(5, function () use ($user_id, $ensemble, $validated) {
            if ($ensemble->users()->where('users.id', $user_id)->exists()) {
                return redirect()->back()->with('warning', __('User is already a member of that ensemble.'));
            }

            $membership = new UserEnsemble([
                'user_id' => $user_id,
                'ensemble_id' => $ensemble->id,
                'instrument_family_id' => $validated['instrument_family_id'],
                'seat_row' => $ensemble->seating_plan_enabled ? $validated['seat_row'] ?? null : null,
                'seat_column' => $ensemble->seating_plan_enabled ? $validated['seat_column'] ?? null : null,
            ]);

            // With the flag off there is no date to choose, so a return follows straight on from the last period.
            $membership->starts_on = Feature::active(MembershipDates::class)
                ? $validated['starts_on'] ?? null
                : $membership->others()->get()->max('ends_on')?->addDay();

            if ($membership->clashes()) {
                throw ValidationException::withMessages(['starts_on' => UserEnsemble::clashMessage()]);
            }

            $membership->save();

            return redirect()->back()->with('status', __('User added to ensemble.'))->with('warning', User::find($user_id)->seatClashWarning());
        });
    }

    private function removeMembership(User $user, Ensemble $ensemble): RedirectResponse
    {
        UserEnsemble::where('user_id', $user->id)
            ->where('ensemble_id', $ensemble->id)
            ->where(UserEnsemble::heldBetween(today()))
            ->firstOrFail()
            ->delete();

        return redirect()->back()->with('status', __('User removed from ensemble.'));
    }
}
