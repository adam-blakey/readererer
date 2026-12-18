<?php

namespace App\Features;

use App\Support\FeatureFlag;

class TermDateFormHelp extends FeatureFlag
{
    public function title(): string
    {
        return __('Term date form help');
    }

    public function description(): string
    {
        return __('On the term form, fills in a date\'s end date from its start date and warns when a date overlaps another date for the same ensemble.');
    }
}
