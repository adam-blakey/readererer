<?php

namespace App\Features;

use App\Support\FeatureFlag;

class FewerPasswordPrompts extends FeatureFlag
{
    public function title(): string
    {
        return __('Fewer password prompts');
    }

    public function description(): string
    {
        return __('Stops asking for the password when creating, editing or archiving users, and when previewing or downloading a Membermojo import. It is still asked for when a role or another user\'s email address changes, a moderator or admin is created, and on the settings, feature flags, import, password and erase pages.');
    }
}
