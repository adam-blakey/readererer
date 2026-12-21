<?php

namespace App\Features;

use App\Support\FeatureFlag;

class RosterReminderTime extends FeatureFlag
{
    public function title(): string
    {
        return __('Setup and van driver reminder time');
    }

    public function description(): string
    {
        return __('Sends the setup and van driver reminders at a set time the day before each date (19:00 unless changed on the settings page), instead of with the attendance list.');
    }
}
