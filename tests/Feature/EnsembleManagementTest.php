<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Models\UserEnsemble;

test('an admin can create an ensemble and the slug is generated from the name', function () {
    $admin = make_user(UserRole::Admin);

    $response = $this->actingAs($admin)->post(route('ensembles.store'), ['name' => 'Wind Band']);

    $ensemble = Ensemble::where('name', 'Wind Band')->first();
    expect($ensemble)->not->toBeNull();
    expect($ensemble->slug)->toBe('wind_band');
    $response->assertRedirect(route('ensembles.show', $ensemble));
});

test('creating an ensemble requires a name', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.store'), [])
        ->assertSessionHasErrors('name');

    expect(Ensemble::count())->toBe(0);
});

test('creating an ensemble rejects an overlong name', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.store'), ['name' => str_repeat('a', 256)])
        ->assertSessionHasErrors('name');

    expect(Ensemble::count())->toBe(0);
});

test('non-admins cannot create ensembles', function () {
    $this->actingAs(make_user(UserRole::Moderator))
        ->post(route('ensembles.store'), ['name' => 'Wind Band'])
        ->assertForbidden();
});

test('the ensemble create form renders', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('ensembles.create'))
        ->assertOk();
});

test('an admin can soft delete an ensemble', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('ensembles.destroy', $ensemble))
        ->assertRedirect();

    expect(Ensemble::find($ensemble->id))->toBeNull();
    expect(Ensemble::withTrashed()->find($ensemble->id))->not->toBeNull();
});

test('non-admins cannot delete ensembles', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Moderator))
        ->delete(route('ensembles.destroy', $ensemble))
        ->assertForbidden();

    expect(Ensemble::find($ensemble->id))->not->toBeNull();
});

test('a soft-deleted ensemble can be restored', function () {
    $ensemble = Ensemble::factory()->create();
    $ensemble->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('ensembles.restore', $ensemble->id))
        ->assertRedirect();

    expect(Ensemble::find($ensemble->id))->not->toBeNull();
});

test('the ensembles index can include soft-deleted records with with_trashed', function () {
    $kept = Ensemble::factory()->create();
    $deleted = Ensemble::factory()->create();
    $deleted->delete();

    $admin = make_user(UserRole::Admin);

    $default = $this->actingAs($admin)->get(route('ensembles.index'));
    expect($default->viewData('entities')->pluck('id')->all())->toBe([$kept->id]);

    $withTrashed = $this->actingAs($admin)->get(route('ensembles.index', ['with_trashed' => 1]));
    expect($withTrashed->viewData('entities')->pluck('id')->sort()->values()->all())
        ->toBe(collect([$kept->id, $deleted->id])->sort()->values()->all());
});

test('the ensembles index shows a member count column', function () {
    $ensemble = Ensemble::factory()->create(['name' => 'Wind Band']);
    join_ensemble(make_user(UserRole::Member), $ensemble);
    join_ensemble(make_user(UserRole::Member), $ensemble);
    join_ensemble(make_user(UserRole::Ensemble), $ensemble);

    $response = $this->actingAs(make_user(UserRole::Admin))->get(route('ensembles.index'));

    $response->assertOk()->assertSee('Members');
    expect($response->viewData('entities')->first()->number_of_members)->toBe(2);
});

test('the ensemble show page displays the member count', function () {
    $ensemble = Ensemble::factory()->create();
    join_ensemble(make_user(UserRole::Member), $ensemble);
    join_ensemble(make_user(UserRole::Member), $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('ensembles.show', $ensemble))
        ->assertOk()
        ->assertSee('2 members');
});

test('the ensemble show page uses a singular member label for a single member', function () {
    $ensemble = Ensemble::factory()->create();
    join_ensemble(make_user(UserRole::Member), $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('ensembles.show', $ensemble))
        ->assertOk()
        ->assertSee('1 member');
});

test('a user can be added to an ensemble with an instrument family and seat', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true]);
    $member = make_user(UserRole::Member);
    $instrumentFamily = make_instrument_family('Percussion');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.members.store', $ensemble), [
            'user_id' => $member->id,
            'instrument_family_id' => $instrumentFamily->id,
            'seat_row' => 'C',
            'seat_column' => '2',
        ])
        ->assertRedirect();

    $pivot = UserEnsemble::where('user_id', $member->id)->where('ensemble_id', $ensemble->id)->first();
    expect($pivot)->not->toBeNull();
    expect($pivot->instrument_family_id)->toBe($instrumentFamily->id);
    expect($pivot->seat)->toBe('C2');
});

test('adding a user to a seating-plan-disabled ensemble ignores the seat', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => false]);
    $member = make_user(UserRole::Member);
    $instrumentFamily = make_instrument_family('Percussion');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.members.store', $ensemble), [
            'user_id' => $member->id,
            'instrument_family_id' => $instrumentFamily->id,
            'seat_row' => 'C',
            'seat_column' => '2',
        ])
        ->assertRedirect();

    $pivot = UserEnsemble::where('user_id', $member->id)->where('ensemble_id', $ensemble->id)->first();
    expect($pivot->instrument_family_id)->toBe($instrumentFamily->id);
    expect($pivot->seat_row)->toBeNull();
    expect($pivot->seat_column)->toBeNull();
});

test('the ensemble edit page renders the seating plan toggle', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true]);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('ensembles.edit', $ensemble))
        ->assertOk()
        ->assertSee('Seating plan enabled')
        ->assertSee('name="seating_plan_enabled"', false)
        ->assertSee('form="ensemble-edit-form"', false);
});

test('saving the ensemble edit page persists the seating plan toggle', function () {
    $ensemble = Ensemble::factory()->create(['name' => 'Strings', 'seating_plan_enabled' => true]);

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), ['name' => 'Strings', 'slug' => $ensemble->slug, 'seating_plan_enabled' => '0'])
        ->assertRedirect(route('ensembles.show', $ensemble));
    expect($ensemble->fresh()->seating_plan_enabled)->toBeFalse();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), ['name' => 'Renamed Strings', 'slug' => $ensemble->slug, 'seating_plan_enabled' => '1'])
        ->assertRedirect();

    $ensemble->refresh();
    expect($ensemble->seating_plan_enabled)->toBeTrue();
    expect($ensemble->name)->toBe('Renamed Strings');
});

test('updating an ensemble requires a name', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), [])
        ->assertSessionHasErrors('name');
});

test('updating an ensemble requires the update ability', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Member))
        ->put(route('ensembles.update', $ensemble), ['name' => 'Nope'])
        ->assertForbidden();
});

test('adding a user to an ensemble validates the user and instrument family', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.members.store', $ensemble), [
            'user_id' => 999999,
            'instrument_family_id' => 999999,
        ])
        ->assertSessionHasErrors(['user_id', 'instrument_family_id']);

    expect(UserEnsemble::count())->toBe(0);
});

test('a user can be removed from an ensemble', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('ensembles.members.destroy', [$ensemble, $member]))
        ->assertRedirect();

    expect(UserEnsemble::where('user_id', $member->id)->where('ensemble_id', $ensemble->id)->exists())
        ->toBeFalse();
});

test('restoring an ensemble that does not exist returns not found', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('ensembles.restore', 999999))
        ->assertNotFound();
});

test('guests cannot add users to an ensemble', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);

    $this->post(route('ensembles.members.store', $ensemble), [
        'user_id' => $member->id,
        'instrument_family_id' => make_instrument_family()->id,
    ])->assertRedirect('/login');

    expect(UserEnsemble::count())->toBe(0);
});

test('removing a user who is not in the ensemble returns not found', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);

    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('ensembles.members.destroy', [$ensemble, $member]))
        ->assertNotFound();
});

test('the ensemble show page renders with management buttons for moderators', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true]);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('ensembles.show', $ensemble))
        ->assertOk()
        ->assertSee('Seating plan')
        ->assertSee('Edit');
});

test('the ensemble show page hides the seating plan button when seating is disabled', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => false]);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('ensembles.show', $ensemble))
        ->assertOk()
        ->assertDontSee('Seating plan')
        ->assertSee('Edit');
});

test('the ensemble show page hides management buttons from ordinary members', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $this->actingAs($member)
        ->get(route('ensembles.show', $ensemble))
        ->assertOk()
        ->assertSee("You're a member!")
        ->assertDontSee('Seating plan');
});

test('the ensemble show page hides polls until the ensemble has members', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('ensembles.show', $ensemble))
        ->assertOk()
        ->assertSee('Add members before polls become available');
});

test('the ensemble show page shows polls once the ensemble has members', function () {
    $ensemble = Ensemble::factory()->create();
    join_ensemble(make_user(UserRole::Member), $ensemble);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('ensembles.show', $ensemble))
        ->assertOk()
        ->assertDontSee('Add members before polls become available');
});

test('the ensemble members table lists members with their instrument and seat', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member, ['first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $instrumentFamily = make_instrument_family('Strings');
    join_ensemble($member, $ensemble, $instrumentFamily, 'C', 2);

    $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('ensembles.members.index', $ensemble))
        ->assertOk()
        ->assertSee('Ada Lovelace')
        ->assertSee('Strings')
        ->assertSee('C2');
});

test('a member of an ensemble can view its members table', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $this->actingAs($member)
        ->get(route('ensembles.members.index', $ensemble))
        ->assertOk();
});

test('a non-member without a management role cannot view an ensemble members table', function () {
    $ensemble = Ensemble::factory()->create();
    $outsider = make_user(UserRole::Member);

    $this->actingAs($outsider)
        ->get(route('ensembles.members.index', $ensemble))
        ->assertForbidden();
});

test('the ensemble members table hides removal controls from ordinary members', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $this->actingAs($member)
        ->get(route('ensembles.members.index', $ensemble))
        ->assertOk()
        ->assertDontSee('Add user');
});

test('the ensemble page only lists terms that still have dates to come', function () {
    $ensemble = Ensemble::factory()->create();
    $pastTerm = Term::factory()->create();
    TermDate::forceCreate([
        'term_id' => $pastTerm->id,
        'start_datetime' => now()->subYear(),
        'end_datetime' => now()->subYear()->addHours(2),
    ]);
    $currentTerm = Term::factory()->create();
    TermDate::forceCreate([
        'term_id' => $currentTerm->id,
        'start_datetime' => now()->subWeek(),
        'end_datetime' => now()->subWeek()->addHours(2),
    ]);
    TermDate::forceCreate([
        'term_id' => $currentTerm->id,
        'start_datetime' => now()->addWeek(),
        'end_datetime' => now()->addWeek()->addHours(2),
    ]);

    $response = $this->actingAs(make_user(UserRole::Admin))->get(route('ensembles.show', $ensemble));

    expect($response->viewData('upcomingTerms')->pluck('id')->all())->toBe([$currentTerm->id]);
});

test('an ensemble whose name gives an existing slug is rejected with a validation error', function () {
    $existing = Ensemble::factory()->create(['name' => 'Wind Band', 'slug' => 'wind_band']);
    $existing->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.store'), ['name' => 'Wind-Band'])
        ->assertSessionHasErrors('name');

    expect(Ensemble::withTrashed()->count())->toBe(1);
});

test('an admin can edit an ensemble slug', function () {
    $ensemble = Ensemble::factory()->create(['name' => 'Strings', 'slug' => 'strings']);

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), ['name' => 'Strings', 'slug' => 'string_section'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('ensembles.show', $ensemble));

    expect($ensemble->fresh()->slug)->toBe('string_section');
});

test('the ensemble edit page renders the slug field', function () {
    $ensemble = Ensemble::factory()->create(['slug' => 'strings']);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('ensembles.edit', $ensemble))
        ->assertOk()
        ->assertSee('name="slug"', false)
        ->assertSee('strings');
});

test('updating an ensemble requires a slug', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), ['name' => 'Strings'])
        ->assertSessionHasErrors('slug');
});

test('an ensemble slug rejects characters that are unsafe in a URL', function () {
    $ensemble = Ensemble::factory()->create(['slug' => 'strings']);

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), ['name' => 'Strings', 'slug' => 'Strings Section!'])
        ->assertSessionHasErrors('slug');

    expect($ensemble->fresh()->slug)->toBe('strings');
});

test('an ensemble cannot take another ensemble\'s slug but may keep its own', function () {
    Ensemble::factory()->create(['slug' => 'taken']);
    $ensemble = Ensemble::factory()->create(['name' => 'Strings', 'slug' => 'strings']);
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)
        ->put(route('ensembles.update', $ensemble), ['name' => 'Strings', 'slug' => 'taken'])
        ->assertSessionHasErrors('slug');
    expect($ensemble->fresh()->slug)->toBe('strings');

    $this->actingAs($admin)
        ->put(route('ensembles.update', $ensemble), ['name' => 'Strings', 'slug' => 'strings'])
        ->assertSessionHasNoErrors();
});

test('creating an ensemble saves its admins', function () {
    $admins = User::factory()->count(2)->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.store'), ['name' => 'Wind Band', 'admins' => $admins->pluck('id')->all()])
        ->assertSessionHasNoErrors();

    expect(Ensemble::where('name', 'Wind Band')->first()->admins->pluck('id')->sort()->values()->all())
        ->toBe($admins->pluck('id')->sort()->values()->all());
});

test('updating an ensemble syncs its admins', function () {
    $ensemble = Ensemble::factory()->create();
    [$kept, $removed, $added] = User::factory()->count(3)->create()->all();
    $ensemble->admins()->attach([$kept->id, $removed->id]);

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), ['name' => $ensemble->name, 'slug' => $ensemble->slug, 'admins' => [$kept->id, $added->id]])
        ->assertSessionHasNoErrors();

    expect($ensemble->admins()->pluck('users.id')->sort()->values()->all())
        ->toBe(collect([$kept->id, $added->id])->sort()->values()->all());
});

test('ensemble admins must be existing, non-deleted users', function (Closure $admin_id) {
    $ensemble = Ensemble::factory()->create();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)
        ->post(route('ensembles.store'), ['name' => 'Wind Band', 'admins' => [$admin_id()]])
        ->assertSessionHasErrors('admins.0');

    $this->actingAs($admin)
        ->put(route('ensembles.update', $ensemble), ['name' => $ensemble->name, 'slug' => $ensemble->slug, 'admins' => [$admin_id()]])
        ->assertSessionHasErrors('admins.0');

    expect(Ensemble::where('name', 'Wind Band')->exists())->toBeFalse();
    expect($ensemble->admins()->count())->toBe(0);
})->with([
    'missing' => fn () => fn () => 999999,
    'deleted' => fn () => fn () => tap(User::factory()->create())->delete()->id,
    'not an id' => fn () => fn () => 'abc',
]);

test('the ensemble forms offer users as admins with the current ones selected', function () {
    $ensemble = Ensemble::factory()->create();
    $current = User::factory()->create(['first_name' => 'Current', 'last_name' => 'Admin']);
    $other = User::factory()->create(['first_name' => 'Other', 'last_name' => 'User']);
    $ensemble->admins()->attach($current);
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('ensembles.create'))
        ->assertOk()
        ->assertSee('name="admins[]"', false);

    $this->actingAs($admin)->get(route('ensembles.edit', $ensemble))
        ->assertOk()
        ->assertSee('name="admins[]"', false)
        ->assertSee('<option value="'.$current->id.'" selected>Current Admin</option>', false)
        ->assertDontSee('<option value="'.$other->id.'" selected>', false);
});

test('adding a user who is already a member of the ensemble is refused', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.members.store', $ensemble), [
            'user_id' => $member->id,
            'instrument_family_id' => make_instrument_family()->id,
        ])
        ->assertRedirect()
        ->assertSessionHas('warning', 'User is already a member of that ensemble.');

    expect(UserEnsemble::where('user_id', $member->id)->where('ensemble_id', $ensemble->id)->count())->toBe(1);
});

test('an archived user cannot be added to an ensemble', function () {
    $ensemble = Ensemble::factory()->create();
    $member = make_user(UserRole::Member);
    $member->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('ensembles.members.store', $ensemble), [
            'user_id' => $member->id,
            'instrument_family_id' => make_instrument_family()->id,
        ])
        ->assertSessionHasErrors('user_id');

    expect(UserEnsemble::count())->toBe(0);
});

test('saving an ensemble keeps archived admins, which the form cannot list', function () {
    $ensemble = Ensemble::factory()->create();
    $visible = make_user(UserRole::Moderator);
    $archived = make_user(UserRole::Moderator);
    $ensemble->admins()->attach([$visible->id, $archived->id]);
    $archived->delete();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('ensembles.update', $ensemble), ['name' => $ensemble->name, 'slug' => $ensemble->slug, 'admins' => [$visible->id]])
        ->assertSessionHasNoErrors();

    $archived->restore();

    expect($ensemble->admins()->pluck('users.id')->all())->toEqualCanonicalizing([$visible->id, $archived->id]);
});

test('omitted ensemble fields keep their current values and the form can clear them', function () {
    $ensemble = Ensemble::factory()->create(['seating_plan_enabled' => true, 'show' => true]);
    $admin = make_user(UserRole::Moderator);
    $ensemble->admins()->attach($admin->id);
    $payload = ['name' => $ensemble->name, 'slug' => $ensemble->slug];

    $this->actingAs(make_user(UserRole::Admin))->put(route('ensembles.update', $ensemble), $payload)->assertSessionHasNoErrors();

    $ensemble->refresh();
    expect($ensemble->seating_plan_enabled)->toBeTrue()
        ->and($ensemble->show)->toBeTrue()
        ->and($ensemble->admins()->count())->toBe(1);

    $this->put(route('ensembles.update', $ensemble), $payload + ['seating_plan_enabled' => '0', 'show' => '0', 'admins' => ['']])->assertSessionHasNoErrors();

    $ensemble->refresh();
    expect($ensemble->seating_plan_enabled)->toBeFalse()
        ->and($ensemble->show)->toBeFalse()
        ->and($ensemble->admins()->count())->toBe(0);
});

test('the ensemble edit form sends a value for every field it can leave blank', function () {
    $ensemble = Ensemble::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('ensembles.edit', $ensemble))
        ->assertSee('name="admins[]" type="hidden" value=""', false)
        ->assertSee('name="seating_plan_enabled" type="hidden" value="0"', false)
        ->assertSee('name="show" type="hidden" value="0"', false);
});
