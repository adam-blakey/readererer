<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class EncryptPersonalData extends FeatureFlag
{
    public function title(): string
    {
        return __('Encrypt personal data');
    }

    public function description(): string
    {
        return __('Encrypt members\' addresses, phone numbers, dates of birth and emergency contacts, register notes, deps\' names, email recipients and sessions in the database. It applies to everyone whatever roles or ensembles are chosen; stored data is converted within the hour, and turning it on or off signs everyone out once.');
    }

    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
