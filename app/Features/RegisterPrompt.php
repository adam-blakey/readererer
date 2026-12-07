<?php

namespace App\Features;

use App\Support\FeatureFlag;

class RegisterPrompt extends FeatureFlag
{
    public function title(): string
    {
        return __('Register prompt on the dashboard');
    }

    public function description(): string
    {
        return __('Asks moderators and admins on the dashboard to take the register for each date that is under way: from when its reminders go out (or its start, with reminders off) until an hour after it ends.');
    }
}
