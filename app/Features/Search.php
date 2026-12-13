<?php

namespace App\Features;

use App\Support\FeatureFlag;

class Search extends FeatureFlag
{
    public function title(): string
    {
        return __('Search');
    }

    public function description(): string
    {
        return __('Adds a search box to every list, and a search in the top bar that finds ensembles, users, terms, dates, locations and the pages and settings each person can open.');
    }
}
