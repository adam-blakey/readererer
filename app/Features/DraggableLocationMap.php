<?php

namespace App\Features;

use App\Support\FeatureFlag;

class DraggableLocationMap extends FeatureFlag
{
    public function title(): string
    {
        return __('Draggable location map');
    }

    public function description(): string
    {
        return __('Lets the map on the edit location form, and a new one on the create form, be dragged to move the pin and set the coordinates.');
    }
}
