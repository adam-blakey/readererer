<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class TermDatePolicy
{
    public function viewAny(User $user)
    {
        if ($user->role->value >= UserRole::Moderator->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function view(User $user, TermDate $termDate)
    {
        if ($user->role->value >= UserRole::Moderator->value) {
            return Response::allow();
        }

        if (! $termDate->term || $termDate->term->hidden) {
            return Response::denyAsNotFound();
        }

        if ($user->ensembles->contains(fn (Ensemble $ensemble) => $termDate->appliesToEnsemble($ensemble) && $user->can('viewPoll', $ensemble))
            || ($user->role->value >= UserRole::Member->value && $this->isOnRoster($user, $termDate))) {
            return Response::allow();
        }

        return Response::deny();
    }

    private function isOnRoster(User $user, TermDate $termDate): bool
    {
        return $termDate->van_driver_id === $user->id
            || ($termDate->setup_group_id !== null
                && $user->setup_groups->concat($user->van_driver_groups)->contains('id', $termDate->setup_group_id));
    }

    public function create(User $user)
    {
        if ($user->role->value >= UserRole::Admin->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function update(User $user, TermDate $termDate)
    {
        if ($user->role->value >= UserRole::Admin->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function sendNotifications(User $user, TermDate $termDate)
    {
        if ($user->role->value >= UserRole::Admin->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function delete(User $user, TermDate $termDate)
    {
        if ($user->role->value >= UserRole::Admin->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function restore(User $user, TermDate $termDate)
    {
        if ($user->role->value >= UserRole::Admin->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function forceDelete(User $user, TermDate $termDate)
    {
        if ($user->role->value >= UserRole::Admin->value) {
            return Response::allow();
        }

        return Response::deny();
    }
}
