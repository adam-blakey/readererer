<?php

namespace App\Features;

use App\Support\FeatureFlag;

class PollMemberView extends FeatureFlag
{
    public function title(): string
    {
        return __('Poll view of one member');
    }

    public function description(): string
    {
        return __("Clicking a member's name on a poll shows only that member, with the dates in rows. This browser remembers the choice for the ensemble's other polls until \"Show everyone\" is clicked or the member leaves the poll.");
    }
}
