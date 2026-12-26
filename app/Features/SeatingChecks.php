<?php

namespace App\Features;

use App\Support\FeatureFlag;

class SeatingChecks extends FeatureFlag
{
    public function title(): string
    {
        return __('Seating plan checks');
    }

    public function description(): string
    {
        return __('Warns on the dashboard and the seating plan when two members have the same seat or a row has an empty seat, and when adding or unarchiving someone gives them a seat that is taken.');
    }
}
