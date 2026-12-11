<?php

namespace App\Features;

use App\Support\FeatureFlag;

class ConcertDayRehearsals extends FeatureFlag
{
    public function title(): string
    {
        return __('Rehearsals on the day');
    }

    public function description(): string
    {
        return __('Lets a date have an arrival time and a rehearsal before it on the same day, such as a rehearsal before a concert, shown on the date\'s page.');
    }
}
