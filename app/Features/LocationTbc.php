<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class LocationTbc extends FeatureFlag
{
    public function title(): string
    {
        return __('Location TBC');
    }

    public function description(): string
    {
        return __('Lets a date\'s location be marked as to be confirmed, shown as TBC in place of the term\'s default location. It applies to everyone whatever roles or ensembles are chosen, because locations also appear in emails.');
    }

    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
