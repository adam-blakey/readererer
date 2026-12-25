<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\UserEnsemble;
use Illuminate\Auth\Access\Response;

class UserEnsemblePolicy
{
    public function viewAny(User $user)
    {
        if ($user->role->value >= UserRole::Moderator->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function view(User $user, UserEnsemble $userEnsemble)
    {
        if ($user->role->value >= UserRole::Moderator->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function create(User $user)
    {
        if ($user->role->value >= UserRole::Moderator->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    /** Whoever can add the member, from the user's page or the ensemble's, can change or delete the membership. */
    public function update(User $user, UserEnsemble $userEnsemble)
    {
        if ($userEnsemble->user->role === UserRole::Ensemble) {
            return Response::denyAsNotFound();
        }

        if ($user->can('manage', $userEnsemble->user) || $user->can('update', $userEnsemble->ensemble)) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function delete(User $user, UserEnsemble $userEnsemble)
    {
        return $this->update($user, $userEnsemble);
    }

    public function restore(User $user, UserEnsemble $userEnsemble)
    {
        if ($user->role >= UserRole::Admin) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function forceDelete(User $user, UserEnsemble $userEnsemble)
    {
        if ($user->role >= UserRole::Admin) {
            return Response::allow();
        }

        return Response::deny();
    }
}
