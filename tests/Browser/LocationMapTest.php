<?php

use App\Enums\UserRole;
use App\Features\DraggableLocationMap;
use App\Models\Location;
use Laravel\Pennant\Feature;

test('dragging the map on the location form moves the pin and saves the new coordinates', function () {
    config(['app.readererer_feature_flags' => [DraggableLocationMap::class => ['enabled' => true]]]);
    Feature::flushCache();
    $location = Location::factory()->create(['latitude' => 51.5, 'longitude' => -0.1]);

    $this->actingAs(make_user(UserRole::Admin));

    visit(route('locations.edit', $location))
        ->drag('[data-location-map] .text-red', 'button[type=submit]')
        ->assertScript('parseFloat(document.getElementById("field-latitude").value) < 51.5')
        ->assertScript('document.querySelectorAll("[data-location-map-tiles] img").length > 0')
        ->click('Update')
        ->assertPathIs("/locations/{$location->id}");

    expect($location->fresh()->latitude)->toBeLessThan(51.5);
});
