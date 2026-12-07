<?php

namespace App\Features;

use App\Support\FeatureFlag;

class ChangePasswordAfterLoginLink extends FeatureFlag
{
    public function title(): string
    {
        return __('Change password after a login link');
    }

    public function description(): string
    {
        return __('Lets a member who logged in with an emailed link change their password without entering their current one.');
    }
}
