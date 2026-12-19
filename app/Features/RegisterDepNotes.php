<?php

namespace App\Features;

use App\Support\FeatureFlag;

class RegisterDepNotes extends FeatureFlag
{
    public function title(): string
    {
        return __('Register dep notes');
    }

    public function description(): string
    {
        return __('When the register is filled from the poll, adds a dep\'s name to the note of the member sending them, after any note already there.');
    }
}
