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
        return __('On the shared ensemble login\'s "Set up your own account" page, members enter their email address to claim their account. A member with no address on file has the one entered saved; otherwise it must match the stored one. The login link is sent to it.');
    }
}
