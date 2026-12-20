<?php

use App\Enums\UserRole;
use App\Features\EnsembleAdminCheckboxes;
use App\Models\Ensemble;
use App\Models\User;
use Laravel\Pennant\Feature;

test('the ensemble edit page lists every user with a tick-box, current admins first and ticked', function () {
    config(['app.readererer_feature_flags' => [EnsembleAdminCheckboxes::class => ['enabled' => true]]]);
    Feature::flushCache();
    $ensemble = Ensemble::factory()->create();
    $other = User::factory()->create(['first_name' => 'Aaron', 'last_name' => 'Aardvark']);
    $admin = User::factory()->create(['first_name' => 'Zed', 'last_name' => 'Zebra']);
    $ensemble->admins()->attach($admin);

    $this->actingAs(make_user(UserRole::Admin))->get(route('ensembles.edit', $ensemble))
        ->assertOk()
        ->assertDontSee('name="admins[]" id="field-admins"', false)
        ->assertSee('<input class="form-check-input m-0" name="admins[]" type="checkbox" value="'.$admin->id.'" checked>', false)
        ->assertSee('<input class="form-check-input m-0" name="admins[]" type="checkbox" value="'.$other->id.'" >', false)
        ->assertSeeInOrder(['Zed Zebra', 'Aaron Aardvark']);
});

test('without the flag the ensemble edit page keeps the multiple select', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))->get(route('ensembles.edit', $ensemble))
        ->assertOk()
        ->assertSee('id="field-admins"', false)
        ->assertDontSee('name="admins[]" type="checkbox"', false);
});
