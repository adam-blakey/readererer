<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class TermDateNames extends FeatureFlag
{
    public function title(): string
    {
        return __('Date names');
    }

    public function description(): string
    {
        return __('Lets a date have its own name, such as "Christmas concert", shown in place of its date and time and alongside them where both are needed. It applies to everyone whatever roles or ensembles are chosen, because the names also appear in emails.');
    }

    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
