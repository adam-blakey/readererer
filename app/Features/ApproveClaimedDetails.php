<?php

namespace App\Features;

use App\Support\FeatureFlag;

class ApproveClaimedDetails extends FeatureFlag
{
    public function title(): string
    {
        return __('Approve claimed accounts\' personal details');
    }

    public function description(): string
    {
        return __('Hides the personal details of an account from the member who claimed it by typing their own email address, until an admin has checked the address and approved them on their user page. Admins see who is waiting on the dashboard. The roles and ensembles are those of the members who have to wait.');
    }
}
