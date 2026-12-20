<?php

use App\Enums\UserRole;
use App\Models\Location;

test('dragging the map on the location form moves the pin and saves the new coordinates', function () {
    $location = Location::factory()->create(['latitude' => 51.5, 'longitude' => -0.1]);

    $this->actingAs(make_user(UserRole::Admin));

    visit(route('locations.edit', $location))
        ->drag('[data-location-map] .text-red', '#field-latitude')
        ->assertScript('parseFloat(document.getElementById("field-latitude").value) < 51.5')
        ->assertScript('document.querySelectorAll("[data-location-map-tiles] img").length > 0')
        ->click('Update')
        ->assertPathIs("/settings/locations/{$location->id}");

    expect($location->fresh()->latitude)->toBeLessThan(51.5);
});
