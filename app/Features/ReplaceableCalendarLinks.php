<?php

namespace App\Features;

use App\Support\FeatureFlag;

class ReplaceableCalendarLinks extends FeatureFlag
{
    public function title(): string
    {
        return __('Replaceable calendar links');
    }

    public function description(): string
    {
        return __('Adds a button beside a calendar link that replaces it with a new one, so anyone who has the old link can no longer see the dates. People replace their own link, and anyone who may edit an ensemble replaces its link.');
    }
}
