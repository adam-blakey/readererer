<?php

namespace App\Features;

use App\Support\FeatureFlag;

class CalendarFeeds extends FeatureFlag
{
    public function title(): string
    {
        return __('Calendar feeds');
    }

    public function description(): string
    {
        return __('Offers calendar subscriptions: each member gets their own, with their replies in the event titles, on a dashboard notice, and each ensemble a general one on its page for its shared login and admins.');
    }
}
