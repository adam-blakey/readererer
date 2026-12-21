<?php

use App\Enums\UserRole;
use App\Features\ModeratorsManageRecords;
use App\Models\DressCode;
use App\Models\Ensemble;
use App\Models\Location;
use App\Models\SetupGroup;
use Laravel\Pennant\Feature;

dataset('records', [
    'ensembles' => ['ensembles', fn () => Ensemble::factory()->create(), ['name' => 'Wind Band']],
    'locations' => ['locations', fn () => Location::factory()->create(), ['name' => 'Hall']],
    'dress codes' => ['dresscodes', fn () => DressCode::factory()->create(), ['name' => 'Black']],
    'setup groups' => ['setupgroups', fn () => SetupGroup::factory()->create(), ['name' => 'Group 9', 'week' => 1, 'color' => 'blue']],
]);

test('moderators can create and edit but not delete records when the flag is on', function (string $resource, Closure $make, array $input) {
    config(['app.readererer_setup_groups' => true, 'app.readererer_feature_flags' => [ModeratorsManageRecords::class => ['enabled' => true]]]);
    Feature::flushCache();
    $record = $make();
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)->get(route("$resource.create"))->assertOk();
    $this->actingAs($moderator)->post(route("$resource.store"), $input)->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($moderator)->get(route("$resource.edit", $record))->assertOk();
    $this->actingAs($moderator)->delete(route("$resource.destroy", $record))->assertForbidden();
    expect($record->fresh()->trashed())->toBeFalse();
})->with('records');

test('moderators cannot create or edit records when the flag is off', function (string $resource, Closure $make, array $input) {
    config(['app.readererer_setup_groups' => true]);
    $record = $make();
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)->get(route("$resource.create"))->assertForbidden();
    $this->actingAs($moderator)->post(route("$resource.store"), $input)->assertForbidden();
    $this->actingAs($moderator)->get(route("$resource.edit", $record))->assertForbidden();
})->with('records');
