<?php

namespace App\Features;

use App\Support\FeatureFlag;

class VerifyEmailChanges extends FeatureFlag
{
    public function title(): string
    {
        return __('Confirm email address changes');
    }

    public function description(): string
    {
        return __('When members change their own email address, the new address only takes effect once they open a link emailed to it, and the old address is told about the change. Moderators and admins changing someone else\'s address still save it straight away.');
    }
}
