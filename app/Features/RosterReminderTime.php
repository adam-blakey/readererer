<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class RosterReminderTime extends FeatureFlag
{
    public function title(): string
    {
        return __('Setup and van driver reminder time');
    }

    public function description(): string
    {
        return __('Sends the setup and van driver reminders at a set time the day before each date (19:00 unless changed on the settings page), instead of with the attendance list. It applies to the whole site, so limiting it to roles or ensembles has no effect.');
    }

    /** The reminders:send command checks this with no user, so roles and ensembles cannot apply. */
    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
