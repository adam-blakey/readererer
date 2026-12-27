<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class UserPolicy
{
    public function viewAny(User $user): Response
    {
        if ($user->role->value >= UserRole::Moderator->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function view(User $user, User $user_): Response
    {
        if ($user_->role === UserRole::Ensemble) {
            return Response::denyAsNotFound();
        }

        if ($user->role->value >= UserRole::Moderator->value || $this->isOwnMemberAccount($user, $user_)) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function create(User $user): Response
    {
        if ($user->role->value >= UserRole::Moderator->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function update(User $user, User $user_): Response
    {
        if ($user_->role === UserRole::Ensemble) {
            return Response::denyAsNotFound();
        }

        if ($this->isOwnMemberAccount($user, $user_)) {
            return Response::allow();
        }

        return $this->manage($user, $user_);
    }

    public function manage(User $user, User $user_): Response
    {
        if ($user_->role === UserRole::Ensemble) {
            return Response::denyAsNotFound();
        }

        if ($user->role === UserRole::Admin || ($user->role === UserRole::Moderator && ($user->is($user_) || $user_->role->value < UserRole::Moderator->value))) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function delete(User $user, User $user_): Response
    {
        if ($user_->role === UserRole::Ensemble) {
            return Response::denyAsNotFound();
        }

        // Only a live admin other than the target can archive an admin, so the last one can never be archived.
        if ($user->is($user_) || $user->trashed()) {
            return Response::deny();
        }

        if ($user->role === UserRole::Admin || ($user->role === UserRole::Moderator && $user_->role->value < UserRole::Moderator->value)) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function restore(User $user, User $user_): Response
    {
        if ($user->role->value >= UserRole::Admin->value) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function erase(User $user, User $user_): Response
    {
        if ($user->role->value >= UserRole::Admin->value && $user->isNot($user_)) {
            return Response::allow();
        }

        return Response::deny();
    }

    public function useTwoFactor(User $user): Response
    {
        return $user->role === UserRole::Ensemble ? Response::deny() : Response::allow();
    }

    public function changePassword(User $user): Response
    {
        return $user->role === UserRole::Ensemble ? Response::deny() : Response::allow();
    }

    public function resetPassword(User $user, User $user_): Response
    {
        if ($user->role->value >= UserRole::Admin->value && $user->isNot($user_)) {
            return Response::allow();
        }

        return Response::deny();
    }

    /** A shared login's link is its ensemble's, which everyone using that login would lose, so only those who may edit the ensemble replace it. */
    public function replaceCalendarLink(User $user, User $user_): Response
    {
        if ($user_->role === UserRole::Ensemble) {
            $ensemble = $user_->ensembles->first();

            return $ensemble && $user->can('update', $ensemble) ? Response::allow() : Response::deny();
        }

        return $user->is($user_) ? Response::allow() : Response::deny();
    }

    public function claim(User $user, User $user_): Response
    {
        if ($user->role !== UserRole::Ensemble
            || $user_->role === UserRole::Ensemble
            || $user_->ensembles->pluck('id')->intersect($user->ensembles->pluck('id'))->isEmpty()) {
            return Response::deny();
        }

        if ($user_->last_login_at !== null) {
            return Response::deny(__('Already set up. Log in with your own details.'));
        }

        if (blank($user_->email) && $user_->role->value > UserRole::Member->value) {
            return Response::deny(__('No email address saved. Ask an admin to add one.'));
        }

        return Response::allow();
    }

    /** The fields in User::OPTIONAL_FIELDS, for someone who may already view the user. */
    public function viewDetails(User $user, User $user_): Response
    {
        return $user->is($user_) && $user_->awaitsDetailsApproval() ? Response::deny() : Response::allow();
    }

    public function approveDetails(User $user, User $user_): Response
    {
        if ($user->role->value >= UserRole::Admin->value && $user->isNot($user_) && $user_->awaitsDetailsApproval()) {
            return Response::allow();
        }

        return Response::deny();
    }

    private function isOwnMemberAccount(User $user, User $user_): bool
    {
        return $user->is($user_) && $user->role->value >= UserRole::Member->value;
    }
}
