<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\UserEnsemble;
use Illuminate\Auth\Access\Response;

class UserEnsemblePolicy
{
    /** Whoever can add the member, from the user's page or the ensemble's, can change or delete the membership. */
    public function update(User $user, UserEnsemble $userEnsemble): Response
    {
        if ($userEnsemble->user->role === UserRole::Ensemble) {
            return Response::denyAsNotFound();
        }

        if ($user->can('manage', $userEnsemble->user) || $user->can('update', $userEnsemble->ensemble)) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function delete(User $user, UserEnsemble $userEnsemble): Response
    {
        return $this->update($user, $userEnsemble);
    }
}
