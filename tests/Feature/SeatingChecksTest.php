<?php

use App\Enums\UserRole;
use App\Features\MembershipDates;
use App\Features\SeatingChecks;
use App\Models\Ensemble;
use App\Models\User;
use Laravel\Pennant\Feature;

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
    config(['app.readererer_feature_flags.'.SeatingChecks::class => ['enabled' => true], 'app.readererer_feature_flags.'.MembershipDates::class => ['enabled' => true]]);
    Feature::flushCache();
    $this->ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true, 'name' => 'Riverside Winds']);
    $this->admin = make_user(UserRole::Admin);
    $this->seat = function (string $name, ?string $row, ?int $column, ?string $starts_on = null, ?string $ends_on = null): User {
        $user = make_user(UserRole::Member, ['first_name' => $name, 'last_name' => 'Player']);
        $user->ensembles()->attach($this->ensemble, ['instrument_family_id' => make_instrument_family()->id, 'seat_row' => $row, 'seat_column' => $column, 'starts_on' => $starts_on, 'ends_on' => $ends_on]);

        return $user;
    };
    $this->problems = fn () => collect($this->ensemble->fresh()->seatProblems())->map->toArray()->pipe(fn ($problems) => [
        'clashes' => array_map(fn (array $members) => array_column($members, 'first_name'), $problems['clashes']),
        'gaps' => $problems['gaps'],
    ]);
});

test('shared and empty seats are found in each row', function () {
    ($this->seat)('Ada', 'A', 1);
    ($this->seat)('Bea', 'A', 1);
    ($this->seat)('Cal', 'A', 3);
    ($this->seat)('Dee', 'B', 5);
    ($this->seat)('Eve', 'B', 10);
    ($this->seat)('Fay', null, null);
    ($this->seat)('Gus', 'C', 1);

    expect(($this->problems)())->toBe(['clashes' => ['A1' => ['Ada', 'Bea']], 'gaps' => ['A2', 'B1–B4', 'B6–B9']]);

    $this->ensemble->forceFill(['seating_plan_enabled' => false])->save();
    expect(($this->problems)())->toBe(['clashes' => [], 'gaps' => []]);
});

test('a seat is only shared by members who are in the ensemble at the same time', function (?string $leaves, ?string $joins, bool $clash) {
    ($this->seat)('Ada', 'A', 1, null, $leaves);
    ($this->seat)('Bea', 'A', 1, $joins);

    expect(($this->problems)()['clashes'])->toBe($clash ? ['A1' => ['Ada', 'Bea']] : []);
})->with([
    'successor starts after they leave' => ['2026-06-30', '2026-07-01', false],
    'successor starts on their last day' => ['2026-06-30', '2026-06-30', true],
    'already left' => ['2026-06-01', null, false],
    'nobody leaving' => [null, '2026-07-01', true],
]);

test('the dashboard and the seating plan list the problems to those who can fix them', function () {
    ($this->seat)('Ada', 'A', 1);
    ($this->seat)('Bea', 'A', 1);
    ($this->seat)('Cal', 'A', 3);
    $lines = ['Seat A1 is shared by Ada Player and Bea Player.', 'Nobody is in A2.'];

    $this->actingAs($this->admin)->get(route('dashboard'))->assertSeeInOrder(['Check the seating plan of Riverside Winds', ...$lines, 'Open seating plan']);
    $this->get(route('ensembles.seating-plan.show', $this->ensemble))->assertSeeInOrder(['The saved seats need checking', ...$lines]);
    $this->actingAs(make_user(UserRole::Moderator))->get(route('dashboard'))->assertOk()->assertDontSee('Check the seating plan');

    config(['app.readererer_feature_flags.'.SeatingChecks::class => ['enabled' => false]]);
    Feature::flushCache();
    $this->actingAs($this->admin)->get(route('dashboard'))->assertDontSee('Check the seating plan');
    $this->get(route('ensembles.seating-plan.show', $this->ensemble))->assertOk()->assertDontSee('need checking');
});

test('a seating plan with no problems shows no warning', function () {
    ($this->seat)('Ada', 'A', 1);
    ($this->seat)('Bea', 'A', 2);

    $this->actingAs($this->admin)->get(route('dashboard'))->assertDontSee('Check the seating plan');
    $this->get(route('ensembles.seating-plan.show', $this->ensemble))->assertDontSee('need checking');
});

test('unarchiving someone whose seat has been taken warns about it', function () {
    $returning = ($this->seat)('Ada', 'A', 1);
    $this->actingAs($this->admin)->delete(route('users.destroy', $returning));
    $this->travelTo('2026-12-01 12:00:00');
    ($this->seat)('Bea', 'A', 1, '2026-09-01');

    $this->patch(route('users.restore', $returning))
        ->assertSessionHas('status', 'User restored.')
        ->assertSessionHas('warning', 'Seat A1 in Riverside Winds is also taken by Bea Player. Change it on the seating plan.');
});

test('adding someone to a taken seat warns about it, and to a free one does not', function () {
    ($this->seat)('Ada', 'A', 1);
    $family = make_instrument_family()->id;
    $this->actingAs($this->admin);
    $add = fn (int $column) => $this->post(route('ensembles.members.store', $this->ensemble), ['user_id' => make_user()->id, 'instrument_family_id' => $family, 'seat_row' => 'A', 'seat_column' => $column]);

    $add(2)->assertSessionHas('status')->assertSessionMissing('warning');
    $add(1)->assertSessionHas('status')->assertSessionHas('warning', fn (?string $warning) => str_contains((string) $warning, 'Ada Player'));

    $this->post(route('users.store'), ['first_name' => 'Hal', 'last_name' => 'Player', 'role' => UserRole::Member->value, 'ensemble' => $this->ensemble->id, 'instrument_family' => $family, 'seat_row' => 'A', 'seat_column' => 2])
        ->assertSessionHas('warning', fn (?string $warning) => str_contains((string) $warning, 'Seat A2'));
});
