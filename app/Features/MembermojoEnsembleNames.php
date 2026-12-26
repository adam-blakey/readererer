<?php

namespace App\Features;

use App\Support\FeatureFlag;

class MembermojoEnsembleNames extends FeatureFlag
{
    public function title(): string
    {
        return __('Membermojo names for ensembles');
    }

    public function description(): string
    {
        return __('Adds a Membermojo name to the ensemble forms, for an ensemble that Membermojo\'s "Which Group" column calls something else. Imports use the names already saved while this is off too.');
    }
}
