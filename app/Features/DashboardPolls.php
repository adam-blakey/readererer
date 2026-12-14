<?php

namespace App\Features;

use App\Support\FeatureFlag;

class DashboardPolls extends FeatureFlag
{
    public function title(): string
    {
        return __('Dashboard polls');
    }

    public function description(): string
    {
        return __('Lists the current polls of each of the user\'s ensembles on the dashboard.');
    }
}
