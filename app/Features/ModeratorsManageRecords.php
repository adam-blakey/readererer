<?php

namespace App\Features;

use App\Support\FeatureFlag;

class ModeratorsManageRecords extends FeatureFlag
{
    public function title(): string
    {
        return __('Moderators manage records');
    }

    public function description(): string
    {
        return __('Lets moderators create and edit ensembles, locations, dress codes and setup groups. Deleting and restoring them stays with admins.');
    }
}
