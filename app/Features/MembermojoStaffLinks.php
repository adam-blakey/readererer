<?php

namespace App\Features;

use App\Support\FeatureFlag;

class MembermojoStaffLinks extends FeatureFlag
{
    public function title(): string
    {
        return __('Link moderators and admins to Membermojo');
    }

    public function description(): string
    {
        return __('Lists the moderators and admins whose email address matches a Membermojo member on the import page, where an admin can approve linking each one. Without it they are always left out of the import.');
    }
}
