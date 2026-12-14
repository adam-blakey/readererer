<?php

namespace App\Features;

use App\Support\FeatureFlag;

class LinkedDates extends FeatureFlag
{
    public function title(): string
    {
        return __('Go to the linked date');
    }

    public function description(): string
    {
        return __("A date's poll links flash that date's row or column on the poll, and its edit link opens and scrolls to that date on the term's form.");
    }
}
