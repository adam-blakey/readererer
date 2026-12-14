<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class RehearsalEnsembles extends FeatureFlag
{
    public function title(): string
    {
        return __('Rehearsal ensembles');
    }

    public function description(): string
    {
        return __('Lets a rehearsal leave out some ensembles, by unticking them on the term form, so it is not on their polls, registers or emails. It applies to everyone whatever roles or ensembles are chosen, because it changes which dates each ensemble has.');
    }

    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
