<?php

use App\Enums\UserRole;
use App\Models\Location;

test('pagination links keep the sort order and filters', function () {
    Location::factory()->count(12)->create();
    $admin = make_user(UserRole::Admin);

    $html = $this->actingAs($admin)->get(route('locations.index', ['orderby' => 'name', 'order' => 'desc', 'with_trashed' => 1]))->assertOk()->getContent();

    expect($html)->toContain('page=2')->toContain('orderby=name')->toContain('order=desc')->toContain('with_trashed=1');
});

test('an allowed page size is used and carried through pagination and sort links', function () {
    Location::factory()->count(30)->create();

    $this->actingAs(make_user(UserRole::Admin))->get(route('locations.index', ['per_page' => 25, 'orderby' => 'name', 'order' => 'asc']))
        ->assertOk()
        ->assertViewHas('entities', fn ($entities) => $entities->perPage() === 25)
        ->assertSee('name="per_page"', false)
        ->assertSee('per_page=25', false);
});

test('a page size outside the allow-list falls back to the default', function (string|array $value) {
    Location::factory()->count(30)->create();

    $this->actingAs(make_user(UserRole::Admin))->get(route('locations.index', ['per_page' => $value]))
        ->assertOk()
        ->assertViewHas('entities', fn ($entities) => $entities->perPage() === 10);
})->with(['9999', '0', '-5', 'abc', '25abc', [['25']]]);

test('a chosen page size is saved for the user and that page', function () {
    Location::factory()->count(30)->create();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('locations.index', ['per_page' => 50]))->assertOk();

    expect($admin->fresh()->setting('table_sizes'))->toBe(['locations.index' => 50]);

    $this->actingAs($admin->fresh())->get(route('locations.index'))
        ->assertViewHas('entities', fn ($entities) => $entities->perPage() === 50);
    $this->actingAs($admin->fresh())->get(route('dresscodes.index'))
        ->assertViewHas('entities', fn ($entities) => $entities->perPage() === 10);
    $this->actingAs(make_user(UserRole::Admin))->get(route('locations.index'))
        ->assertViewHas('entities', fn ($entities) => $entities->perPage() === 10);
});

test('a member cannot open a paginated index they may not view', function () {
    Location::factory()->count(12)->create();

    $this->actingAs(make_user(UserRole::Member))->get(route('locations.index', ['per_page' => 25]))->assertForbidden();
});
