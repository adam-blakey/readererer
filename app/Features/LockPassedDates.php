<?php

namespace App\Features;

use App\Support\FeatureFlag;

class LockPassedDates extends FeatureFlag
{
    public function title(): string
    {
        return __('Lock passed dates');
    }

    public function description(): string
    {
        return __('Closes poll replies for everyone, moderators and admins included, once a date has started, and strikes out and greys the date on the poll.');
    }
}
