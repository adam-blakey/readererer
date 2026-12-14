<?php

namespace App\Features;

use App\Support\FeatureFlag;

class TwoFactorStatus extends FeatureFlag
{
    public function title(): string
    {
        return __('Two-factor status');
    }

    public function description(): string
    {
        return __('Shows whether each user has turned on two-factor authentication, as a column in the users list and on their user page.');
    }
}
