<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;

class SeatRowNames extends FeatureFlag
{
    public function title(): string
    {
        return __('Seating row names');
    }

    public function description(): string
    {
        return __('Lets a seating plan give a row its own name, such as "Strings", shown in place of "Row A" on its PDFs. It applies to everyone whatever roles or ensembles are chosen, because the PDFs are also emailed.');
    }

    public function resolve(?User $user): bool
    {
        return static::released();
    }
}
