<?php

namespace App\Features;

use App\Support\FeatureFlag;

class DashboardNotices extends FeatureFlag
{
    public function title(): string
    {
        return __('Dashboard notices');
    }

    public function description(): string
    {
        return __('Shows notices on the dashboard, such as one suggesting installing the app. Each can be dismissed, which moves it to a "Dismissed notices" section at the bottom of the dashboard.');
    }
}
