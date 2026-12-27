<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class DelayedRosterEmails extends FeatureFlag
{
    public function title(): string
    {
        return __('Wait before roster change emails');
    }

    public function description(): string
    {
        return __('Waits until the setup groups and van drivers have not changed for a while (15 minutes unless changed on the settings page), then sends each person affected one email about all the changed dates, leaving out changes that were undone. It does not wait when a changed date starts within an hour. It needs the cron job that runs the scheduler, and applies to the whole site, so limiting it to roles or ensembles has no effect.');
    }

    /** The reminders:send command checks this with no user, so roles and ensembles cannot apply. */
    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
