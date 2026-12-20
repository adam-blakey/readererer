<?php

namespace App\Features;

use App\Support\FeatureFlag;

class EnsembleAdminCheckboxes extends FeatureFlag
{
    public function title(): string
    {
        return __('Ensemble admin checkboxes');
    }

    public function description(): string
    {
        return __('On the ensemble edit page, chooses the ensemble\'s admins with a tick-box beside each user, current admins first, instead of a multiple select where one click without Ctrl drops every other admin.');
    }
}
