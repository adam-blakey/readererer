<?php

namespace App\Features;

use App\Support\FeatureFlag;

class DueRegisters extends FeatureFlag
{
    public function title(): string
    {
        return __('Due registers');
    }

    public function description(): string
    {
        return __('Lists every date whose register is due at the top of the register page, with a link for each ensemble that meets.');
    }
}
