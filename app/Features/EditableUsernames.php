<?php

namespace App\Features;

use App\Support\FeatureFlag;

class EditableUsernames extends FeatureFlag
{
    public function title(): string
    {
        return __('Editable usernames');
    }

    public function description(): string
    {
        return __('Lets moderators and admins change a user\'s username on the edit user form. New users still get a generated username.');
    }
}
