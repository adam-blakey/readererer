<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class LoginWithEmail extends FeatureFlag
{
    public function title(): string
    {
        return __('Log in with email address');
    }

    public function description(): string
    {
        return __('Lets members log in with their email address as well as their username. It applies to everyone whatever roles or ensembles are chosen, because nobody is logged in yet on the login page.');
    }

    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
