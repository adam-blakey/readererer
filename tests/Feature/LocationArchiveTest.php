<?php

use App\Enums\UserRole;
use App\Models\Location;

test('the location index can include archived records', function () {
    $kept = Location::factory()->create(['name' => 'Brahms Hall']);
    $trashed = Location::factory()->create(['name' => 'Respighi Hall']);
    $trashed->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('locations.index'))
        ->assertOk()->assertSee('Brahms Hall')->assertDontSee('Respighi Hall');

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('locations.index', ['with_trashed' => 1]))
        ->assertOk()->assertSee('Brahms Hall')->assertSee('Respighi Hall');
});

test('a deleted location is archived and can be restored by an admin', function () {
    $admin = make_user(UserRole::Admin);
    $location = Location::factory()->create();

    $this->actingAs($admin)->delete(route('locations.destroy', $location))->assertRedirect();
    expect($location->fresh()->trashed())->toBeTrue();

    $this->actingAs($admin)->patch(route('locations.restore', $location->id))->assertRedirect();
    expect($location->fresh()->trashed())->toBeFalse();
});

test('moderators and members cannot archive or restore a location', function (UserRole $role) {
    $location = Location::factory()->create();
    $user = make_user($role);

    $this->actingAs($user)->delete(route('locations.destroy', $location))->assertForbidden();
    expect($location->fresh()->trashed())->toBeFalse();

    $location->delete();
    $this->actingAs($user)->patch(route('locations.restore', $location->id))->assertForbidden();
    expect($location->fresh()->trashed())->toBeTrue();
})->with([UserRole::Moderator, UserRole::Member]);
