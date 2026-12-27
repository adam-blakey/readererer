<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\User;
use App\Models\UserEnsemble;
use App\Services\MembermojoImporter;
use Illuminate\Support\Facades\Cache;

function add_period(User $user, Ensemble $ensemble, ?string $starts_on, ?string $ends_on, array $attributes = []): UserEnsemble
{
    return UserEnsemble::create($attributes + [
        'user_id' => $user->id,
        'ensemble_id' => $ensemble->id,
        'instrument_family_id' => make_instrument_family()->id,
        'starts_on' => $starts_on,
        'ends_on' => $ends_on,
    ]);
}

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
    $this->ensemble = Ensemble::factory()->create();
    $this->user = make_user();
});

test('only memberships that have not ended count as belonging to an ensemble', function (?string $starts_on, ?string $ends_on, bool $belongs) {
    add_period($this->user, $this->ensemble, $starts_on, $ends_on);

    expect($this->ensemble->users()->count())->toBe((int) $belongs)
        ->and($this->user->ensembles()->count())->toBe((int) $belongs)
        ->and(Ensemble::withCount('users')->first()->number_of_members)->toBe((int) $belongs)
        ->and(User::whereHas('ensembles', fn ($query) => $query->whereKey($this->ensemble))->count())->toBe((int) $belongs)
        ->and($this->user->can('view', $this->ensemble))->toBe($belongs);
})->with([
    'no dates' => [null, null, true],
    'last day today' => ['2026-01-01', '2026-06-15', true],
    'ended yesterday' => ['2026-01-01', '2026-06-14', false],
    'due to start' => ['2026-09-01', null, true],
]);

test('a user can leave and return, and only the period that has not ended is listed', function () {
    add_period($this->user, $this->ensemble, '2020-01-01', '2022-12-31');
    $current = add_period($this->user, $this->ensemble, '2026-01-01', null);

    expect($this->ensemble->users()->sole()->pivot->id)->toBe($current->id)
        ->and($this->user->memberships()->count())->toBe(2);
});

test('a current member cannot be added again', function (string $route) {
    add_period($this->user, $this->ensemble, '2026-01-01', null);
    [$parameter, $field] = $route === 'ensembles.members.store'
        ? [$this->ensemble, ['user_id' => $this->user->id]]
        : [$this->user, ['ensemble_id' => $this->ensemble->id]];

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route($route, $parameter), $field + ['instrument_family_id' => make_instrument_family()->id])
        ->assertSessionHas('warning', 'User is already a member of that ensemble.');

    expect($this->user->memberships()->count())->toBe(1);
})->with(['ensembles.members.store', 'users.ensembles.store']);

test('someone who left can be added again', function () {
    add_period($this->user, $this->ensemble, '2020-01-01', '2022-12-31');

    $this->actingAs(make_user(UserRole::Admin))->post(route('ensembles.members.store', $this->ensemble), [
        'user_id' => $this->user->id,
        'instrument_family_id' => make_instrument_family()->id,
    ])->assertSessionHas('status');

    expect($this->user->memberships()->count())->toBe(2);
});

test('saving the seating plan, removing and importing change the current period, not an earlier one', function () {
    $earlier = add_period($this->user, $this->ensemble, '2020-01-01', '2022-12-31', ['seat_row' => 'C', 'seat_column' => '3']);
    $current = add_period($this->user, $this->ensemble, '2026-01-01', null);
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->put(route('ensembles.seating-plan.update', $this->ensemble), [
        'seating_plan' => json_encode(['A' => [['id' => $this->user->id, 'column' => 1]]]),
    ])->assertSessionHasNoErrors();

    expect($earlier->fresh()->seat)->toBe('C3')->and($current->fresh()->seat)->toBe('A1');

    $this->user->forceFill(['membermojo_id' => 1])->save();
    membermojo_import($this->user, $this->ensemble, 'Harp');

    expect($earlier->fresh()->instrumentFamily->name)->toBe('Test Family')
        ->and($current->fresh()->instrumentFamily->name)->toBe('Harp');

    $this->actingAs($admin)->delete(route('ensembles.members.destroy', [$this->ensemble, $this->user]));

    expect($this->user->memberships()->pluck('id')->all())->toBe([$earlier->id]);
});

test('importing from Membermojo starts a membership on the member since date and leaves an ended one alone', function () {
    $this->user->forceFill(['membermojo_id' => 1])->save();
    membermojo_import($this->user, $this->ensemble);

    $membership = $this->user->memberships()->sole();
    expect($membership->starts_on->toDateString())->toBe('2018-06-24');

    $membership->update(['ends_on' => '2026-01-31']);
    $result = membermojo_import($this->user, $this->ensemble);

    expect($this->user->memberships()->sole()->ends_on->toDateString())->toBe('2026-01-31')
        ->and($result['warnings'])->toContain("{$this->user->name}'s membership of {$this->ensemble->name} has ended in Readererer, so they were not added to it again.")
        ->and($result['issues'])->toBe(['Not added to an ensemble: their membership has ended' => [1]]);
});

test('erasing a user deletes every period of membership', function () {
    add_period($this->user, $this->ensemble, '2020-01-01', '2022-12-31');
    add_period($this->user, $this->ensemble, '2026-01-01', null);

    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('users.erase', $this->user), ['confirm_name' => $this->user->name])
        ->assertSessionHasNoErrors();

    expect($this->user->memberships()->exists())->toBeFalse();
});

function membermojo_import(User $user, Ensemble $ensemble, string $instrument = ''): array
{
    return (new MembermojoImporter([[
        MembermojoImporter::ID => '1',
        'First name' => $user->first_name,
        'Last name' => $user->last_name,
        'Email' => '',
        'Member since' => '2018-06-24',
        'Which Group' => $ensemble->name,
        'Instrument' => $instrument,
    ]]))->import();
}

test('no second request can add the same member while one is being added', function () {
    $user = make_user();
    $ensemble = Ensemble::factory()->create();
    $free = null;
    UserEnsemble::creating(function () use (&$free, $user, $ensemble) {
        $free = Cache::lock("add-membership|{$user->id}|{$ensemble->id}")->get();
    });

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.ensembles.store', $user), ['ensemble_id' => $ensemble->id, 'instrument_family_id' => make_instrument_family()->id])
        ->assertSessionHas('status', 'User added to ensemble.');

    expect($free)->toBeFalse()
        ->and(Cache::lock("add-membership|{$user->id}|{$ensemble->id}")->get())->toBeTrue();
});
