<?php

namespace App\Features;

use App\Support\FeatureFlag;

class RosterOverview extends FeatureFlag
{
    public function title(): string
    {
        return __('Roster overview');
    }

    public function description(): string
    {
        return __('Shows each date\'s setup group and van driver on the upcoming rehearsals page, and the next van drivers in order on admins\' dashboards.');
    }
}
