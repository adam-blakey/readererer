<?php

namespace App\Features;

use App\Support\FeatureFlag;

class TestReminders extends FeatureFlag
{
    public function title(): string
    {
        return __('Test reminders');
    }

    public function description(): string
    {
        return __('Lets admins schedule a test email on the settings page, which the scheduled reminders command sends at the chosen time, to check that scheduled reminders are working.');
    }
}
