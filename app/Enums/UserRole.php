<?php

namespace App\Enums;

use App\Models\User;

enum UserRole: int
{
    case Guest = 0; // No access to anything.
    case Ensemble = 1; // Generic ensemble login; only able to update polls.
    case Member = 2; // Standard access; view most things, edit and update very little.
    case Moderator = 3; // View and edit of most things; can't change important config settings.
    case Admin = 4; // Full access to everything.

    public const array GOOGLE_REGISTRATION_ROLES = [self::Guest, self::Member];

    /** @return list<self> Shared ensemble logins are only made with their ensemble, so no one can assign that role. Only admins can make someone a moderator or admin. */
    public static function assignableBy(User $user): array
    {
        return array_values(array_filter(self::cases(), fn (self $role) => $role !== self::Ensemble && ($user->role === self::Admin || $role->value < self::Moderator->value)));
    }

    public function label(): string
    {
        return match ($this) {
            self::Guest => __('Guest'),
            self::Ensemble => __('Ensemble'),
            self::Member => __('Member'),
            self::Moderator => __('Moderator'),
            self::Admin => __('Admin'),
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::Moderator => 'bg-red text-red-fg',
            self::Admin => 'bg-dark text-dark-fg',
            default => 'bg-blue text-blue-fg',
        };
    }
}
