<?php

namespace App\Features;

use App\Support\FeatureFlag;

class ClaimWithEmail extends FeatureFlag
{
    public function title(): string
    {
        return __('Claim accounts with a new email address');
    }

    public function description(): string
    {
        return __('On the shared ensemble login\'s "Set up your own account" page, members with no email address can enter their own, which is saved to their account and sent the login link.');
    }
}
