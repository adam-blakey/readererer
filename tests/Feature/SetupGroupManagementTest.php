<?php

use App\Enums\Color;
use App\Enums\UserRole;
use App\Models\SetupGroup;

test('a setup group can be created with van drivers', function () {
    $driverOne = make_user();
    $driverTwo = make_user();

    $response = $this->actingAs(make_user(UserRole::Admin))->post(route('setupgroups.store'), [
        'name' => 'Group A',
        'week' => 2,
        'color' => 'blue',
        'van_drivers' => [$driverOne->id, $driverTwo->id],
    ]);

    $setupGroup = SetupGroup::where('name', 'Group A')->first();
    expect($setupGroup)->not->toBeNull();
    expect($setupGroup->week)->toBe(2);
    expect($setupGroup->color)->toBe(Color::Blue);
    expect($setupGroup->van_drivers->pluck('id')->sort()->values()->all())
        ->toBe(collect([$driverOne->id, $driverTwo->id])->sort()->values()->all());
    $response->assertRedirect(route('setupgroups.show', $setupGroup));
});

test('a setup group can be created without van drivers', function () {
    $this->actingAs(make_user(UserRole::Admin))->post(route('setupgroups.store'), [
        'name' => 'Group B',
        'week' => 0,
        'color' => 'red',
    ])->assertRedirect();

    $setupGroup = SetupGroup::where('name', 'Group B')->first();
    expect($setupGroup)->not->toBeNull();
    expect($setupGroup->van_drivers)->toHaveCount(0);
});

test('a setup group can have a mailing list email', function () {
    $this->actingAs(make_user(UserRole::Admin))->post(route('setupgroups.store'), [
        'name' => 'Group C',
        'week' => 0,
        'color' => 'red',
        'mailing_list_email' => 'not an address',
    ])->assertSessionHasErrors('mailing_list_email');

    $this->post(route('setupgroups.store'), [
        'name' => 'Group C',
        'week' => 0,
        'color' => 'red',
        'mailing_list_email' => 'setup-c@example.org',
    ])->assertRedirect();

    $setupGroup = SetupGroup::where('name', 'Group C')->first();
    expect($setupGroup->mailing_list_email)->toBe('setup-c@example.org');

    $this->get(route('setupgroups.edit', $setupGroup))->assertSee('type="email"', false)->assertSee('setup-c@example.org');
});

test('creating a setup group requires a name, week and colour', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('setupgroups.store'), [])
        ->assertSessionHasErrors(['name', 'week', 'color']);

    expect(SetupGroup::count())->toBe(0);
});

test('creating a setup group rejects an out-of-range week', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('setupgroups.store'), [
            'name' => 'Group A',
            'week' => 11,
            'color' => 'blue',
        ])
        ->assertSessionHasErrors('week');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('setupgroups.store'), [
            'name' => 'Group A',
            'week' => -1,
            'color' => 'blue',
        ])
        ->assertSessionHasErrors('week');

    expect(SetupGroup::count())->toBe(0);
});

test('creating a setup group rejects van drivers who are not users', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('setupgroups.store'), [
            'name' => 'Group A',
            'color' => 'blue',
            'van_drivers' => [999999],
        ])
        ->assertSessionHasErrors('van_drivers.0');

    expect(SetupGroup::count())->toBe(0);
});

test('updating a setup group replaces its attributes and van drivers', function () {
    $setupGroup = SetupGroup::factory()->create();
    $oldDriver = make_user();
    $newDriver = make_user();
    $setupGroup->van_drivers()->attach($oldDriver->id, ['sort' => 0]);

    $response = $this->actingAs(make_user(UserRole::Admin))->patch(route('setupgroups.update', $setupGroup), [
        'name' => 'Group Z',
        'week' => 3,
        'color' => 'green',
        'van_drivers' => [$newDriver->id],
    ]);

    $response->assertRedirect(route('setupgroups.show', $setupGroup));

    $setupGroup->refresh();
    expect($setupGroup->name)->toBe('Group Z');
    expect($setupGroup->week)->toBe(3);
    expect($setupGroup->color)->toBe(Color::Green);
    expect($setupGroup->van_drivers->pluck('id')->all())->toBe([$newDriver->id]);
});

test('updating a setup group keeps when its existing van drivers joined', function () {
    $setupGroup = SetupGroup::factory()->create();
    $driver = make_user();
    $setupGroup->van_drivers()->attach($driver->id, ['sort' => 0, 'created_at' => '2025-01-01 00:00:00']);

    $this->actingAs(make_user(UserRole::Admin))->patch(route('setupgroups.update', $setupGroup), [
        'name' => 'Group A',
        'week' => 1,
        'color' => 'blue',
        'van_drivers' => [$driver->id],
    ]);

    expect($setupGroup->fresh()->van_drivers->first()->pivot->created_at->toDateString())->toBe('2025-01-01');
});

test('updating a setup group without van drivers removes them all', function () {
    $setupGroup = SetupGroup::factory()->create();
    $driver = make_user();
    $setupGroup->van_drivers()->attach($driver->id, ['sort' => 0]);

    $this->actingAs(make_user(UserRole::Admin))->patch(route('setupgroups.update', $setupGroup), [
        'name' => 'Group A',
        'week' => 1,
        'color' => 'blue',
    ]);

    expect($setupGroup->fresh()->van_drivers)->toHaveCount(0);
});

test('an invalid update leaves the setup group untouched', function () {
    $setupGroup = SetupGroup::factory()->create(['name' => 'Group A']);
    $driver = make_user();
    $setupGroup->van_drivers()->attach($driver->id, ['sort' => 0]);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('setupgroups.update', $setupGroup), [
            'name' => 'Group Z',
            'week' => 99,
            'color' => 'green',
            'van_drivers' => [999999],
        ])
        ->assertSessionHasErrors(['week', 'van_drivers.0']);

    $setupGroup->refresh();
    expect($setupGroup->name)->toBe('Group A');
    expect($setupGroup->van_drivers->pluck('id')->all())->toBe([$driver->id]);
});

test('a setup group can be soft deleted and restored through the endpoints', function () {
    // Regression: declared `created_at`/`updated_at` properties shadowed the attributes and broke destroy.
    $setupGroup = SetupGroup::factory()->create();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->delete(route('setupgroups.destroy', $setupGroup))->assertRedirect();
    expect(SetupGroup::find($setupGroup->id))->toBeNull();
    expect(SetupGroup::withTrashed()->find($setupGroup->id))->not->toBeNull();

    $this->actingAs($admin)->patch(route('setupgroups.restore', $setupGroup->id))->assertRedirect();
    expect(SetupGroup::find($setupGroup->id))->not->toBeNull();
});

test('guests cannot create setup groups', function () {
    $this->post(route('setupgroups.store'), [
        'name' => 'Group A',
        'color' => 'blue',
    ])->assertRedirect('/login');

    expect(SetupGroup::count())->toBe(0);
});

test('the setup group show and create pages render', function () {
    $setupGroup = SetupGroup::factory()->create();
    $user = make_user(UserRole::Admin);

    $this->actingAs($user)->get(route('setupgroups.show', $setupGroup))->assertOk();
    $this->actingAs($user)->get(route('setupgroups.create'))->assertOk();
    $this->actingAs($user)->get(route('setupgroups.edit', $setupGroup))->assertOk();
});
