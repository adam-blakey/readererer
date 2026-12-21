<?php

namespace App\Features;

use App\Support\FeatureFlag;

class MembershipDates extends FeatureFlag
{
    public function title(): string
    {
        return __('Membership dates');
    }

    public function description(): string
    {
        return __('Records when each member joined and left an ensemble, instead of removing them, and shows upcoming and former members on its members page. Someone who leaves and returns keeps both periods.');
    }
}
