<?php

namespace App\Features;

use App\Support\FeatureFlag;

class MembermojoHistory extends FeatureFlag
{
    public function title(): string
    {
        return __('Membermojo import history');
    }

    public function description(): string
    {
        return __('Lists the latest Membermojo imports on the import page: who or what started each one, whether it worked, and which users it created, changed, skipped or archived. Imports are recorded while this is off too.');
    }
}
