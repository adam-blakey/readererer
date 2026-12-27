<?php

use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Mail\AttendanceListMail;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\Location;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;

test('a term can be created with term dates', function () {
    $ensemble = Ensemble::factory()->create();

    $response = $this->actingAs(make_user(UserRole::Admin))->post(route('terms.store'), [
        'name' => 'Spring 2026',
        'slug' => 'spring-2026',
        'term_dates' => [
            [
                'start_datetime' => '2026-01-05 19:00:00',
                'end_datetime' => '2026-01-05 21:00:00',
            ],
            [
                'start_datetime' => '2026-03-20 19:30:00',
                'end_datetime' => '2026-03-20 22:00:00',
                'ensemble_ids' => [$ensemble->id],
            ],
        ],
    ]);

    $term = Term::where('slug', 'spring-2026')->first();
    expect($term)->not->toBeNull();
    $response->assertRedirect(route('terms.show', $term));

    expect($term->term_dates)->toHaveCount(2);
    expect($term->number_of_rehearsals)->toBe(1);
    expect($term->number_of_concerts)->toBe(1);
    expect($term->term_dates->last()->concert_ensembles->modelKeys())->toBe([$ensemble->id]);
});

test('a term date can have its time to be confirmed and a location', function () {
    $location = Location::factory()->create(['name' => 'Town Hall']);

    $default = Location::factory()->create(['name' => 'Church Hall']);

    $this->actingAs(make_user(UserRole::Admin))->post(route('terms.store'), [
        'name' => 'Spring 2026',
        'slug' => 'spring-2026',
        'location_id' => $default->id,
        'term_dates' => [
            ['start_datetime' => '2026-01-05 19:00:00', 'end_datetime' => '2026-01-05 21:00:00', 'time_tbc' => '1', 'location_id' => $location->id],
            ['start_datetime' => '2026-01-12 19:00:00', 'end_datetime' => '2026-01-12 21:00:00'],
        ],
    ]);

    [$tbc, $confirmed] = Term::firstWhere('slug', 'spring-2026')->term_dates->sortBy('start_datetime')->values();
    expect($tbc->time_tbc)->toBeTrue()
        ->and($tbc->location->is($location))->toBeTrue()
        ->and($confirmed->time_tbc)->toBeFalse()
        ->and($confirmed->location_id)->toBeNull()
        ->and($tbc->term->location->is($default))->toBeTrue();

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.show', $tbc->term))
        ->assertSeeInOrder(['Church Hall', 'Mon, 5 Jan 2026', 'TBC', 'Town Hall', 'Mon, 12 Jan 2026', '19:00–21:00', 'Church Hall']);
});

test('a term date\'s location can be marked TBC over the term\'s default', function () {
    $this->actingAs(make_user(UserRole::Admin))->post(route('terms.store'), [
        'name' => 'Spring 2026',
        'slug' => 'spring-2026',
        'location_id' => Location::factory()->create(['name' => 'Church Hall'])->id,
        'term_dates' => [
            ['start_datetime' => '2026-01-05 19:00:00', 'end_datetime' => '2026-01-05 21:00:00', 'location_tbc' => '1', 'location_id' => Location::factory()->create()->id],
        ],
    ]);

    $termDate = Term::firstWhere('slug', 'spring-2026')->term_dates->sole();
    expect($termDate->location_tbc)->toBeTrue()
        ->and($termDate->location_id)->toBeNull()
        ->and($termDate->location_label)->toBe('TBC');
});

test('creating a term requires a name and a unique slug', function () {
    Term::factory()->create(['slug' => 'spring-2026']);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('terms.store'), ['name' => 'Spring 2026', 'slug' => 'spring-2026'])
        ->assertSessionHasErrors('slug');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('terms.store'), [])
        ->assertSessionHasErrors(['name', 'slug']);

    expect(Term::count())->toBe(1);
});

test('updating a term syncs its term dates', function () {
    $term = Term::factory()->create();
    $kept = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2026-01-05 19:00:00',
        'end_datetime' => '2026-01-05 21:00:00',
    ]);
    $removed = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2026-01-12 19:00:00',
        'end_datetime' => '2026-01-12 21:00:00',
    ]);

    $response = $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => 'Renamed Term',
        'slug' => $term->slug,
        'term_dates' => [
            [
                'id' => $kept->id,
                'start_datetime' => '2026-01-06 19:00:00',
                'end_datetime' => '2026-01-06 21:00:00',
            ],
            [
                'start_datetime' => '2026-02-02 19:00:00',
                'end_datetime' => '2026-02-02 21:00:00',
            ],
            ['id' => $removed->id, 'deleted' => '1'],
        ],
    ]);

    $response->assertRedirect(route('terms.show', $term));

    $term->refresh();
    expect($term->name)->toBe('Renamed Term');
    expect($term->term_dates->pluck('id'))->not->toContain($removed->id);
    expect($kept->fresh()->start_datetime->format('Y-m-d'))->toBe('2026-01-06');
    expect($term->term_dates)->toHaveCount(2);
});

test('updating a term syncs each date\'s concert ensembles, and none makes it a rehearsal', function () {
    [$wind, $brass, $strings] = Ensemble::factory()->count(3)->create()->all();
    $term = Term::factory()->create();
    $concert = make_term_date($term, $strings);
    $becomesRehearsal = make_term_date($term, $wind);

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [
            [
                'id' => $concert->id,
                'start_datetime' => '2026-03-20 19:30:00',
                'end_datetime' => '2026-03-20 22:00:00',
                'ensemble_ids' => [$wind->id, $brass->id],
            ],
            [
                'id' => $becomesRehearsal->id,
                'start_datetime' => '2026-03-27 19:30:00',
                'end_datetime' => '2026-03-27 22:00:00',
                'ensemble_ids' => [],
            ],
        ],
    ])->assertRedirect(route('terms.show', $term));

    expect($concert->concert_ensembles()->pluck('ensembles.id')->sort()->values()->all())->toBe(collect([$wind->id, $brass->id])->sort()->values()->all());
    expect($becomesRehearsal->fresh()->is_concert)->toBeFalse();
});

test('the same ensemble can play concerts on several dates in a term', function () {
    $wind = Ensemble::factory()->create();
    $term = Term::factory()->create();
    $first = make_term_date($term);
    $second = make_term_date($term);

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [
            ['id' => $first->id, 'start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00', 'ensemble_ids' => [$wind->id]],
            ['id' => $second->id, 'start_datetime' => '2026-03-27 19:30:00', 'end_datetime' => '2026-03-27 22:00:00', 'ensemble_ids' => [$wind->id]],
        ],
    ])->assertSessionHasNoErrors();

    expect($first->concert_ensembles()->pluck('ensembles.id')->all())->toBe([$wind->id])
        ->and($second->concert_ensembles()->pluck('ensembles.id')->all())->toBe([$wind->id]);
});

test('updating a term without term dates keeps its dates', function () {
    $term = Term::factory()->create();
    TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2026-01-05 19:00:00',
        'end_datetime' => '2026-01-05 21:00:00',
    ]);

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
    ])->assertSessionHasNoErrors();

    expect($term->fresh()->term_dates)->toHaveCount(1);
});

test('a date is deleted only when its row is marked deleted', function () {
    $term = Term::factory()->create();
    $kept = make_term_date($term);
    $left = make_term_date($term);
    $removed = make_term_date($term);

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [
            ['id' => $kept->id, 'start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00'],
            ['id' => $removed->id, 'deleted' => '1'],
        ],
    ])->assertSessionHasNoErrors();

    expect($term->term_dates()->pluck('id')->all())->toBe([$kept->id, $left->id])
        ->and($kept->fresh()->start_datetime->format('Y-m-d'))->toBe('2026-03-20');
});

test('every date can be removed with the deleted flag, leaving a term with none', function () {
    $term = Term::factory()->create();
    $dates = [make_term_date($term), make_term_date($term)];

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => array_map(fn ($date) => ['id' => $date->id, 'deleted' => '1'], $dates),
    ])->assertSessionHasNoErrors();

    expect($term->fresh()->term_dates)->toHaveCount(0);
});

test('a deleted row with invalid fields still saves, and one for another term deletes nothing', function () {
    $term = Term::factory()->create(['slug' => 'this-term']);
    $removed = make_term_date($term);
    $foreign = make_term_date(Term::factory()->create(['slug' => 'other-term']));
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => [
        ['id' => $removed->id, 'deleted' => '1', 'start_datetime' => '', 'end_datetime' => 'nonsense', 'type' => 'party'],
    ]])->assertSessionHasNoErrors();
    expect($term->term_dates()->count())->toBe(0);

    $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => [
        ['id' => $foreign->id, 'deleted' => '1'],
    ]])->assertSessionHasErrors('term_dates.0.id');
    expect($foreign->fresh())->not->toBeNull();
});

test('a new row that was removed before saving is ignored', function () {
    $this->actingAs(make_user(UserRole::Admin))->post(route('terms.store'), ['name' => 'Spring', 'slug' => 'spring', 'term_dates' => [
        ['deleted' => '1'],
        ['start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00'],
    ]])->assertSessionHasNoErrors();

    expect(Term::firstWhere('slug', 'spring')->term_dates)->toHaveCount(1);
});

test('a date that is left out of an update keeps its concert ensembles, and an empty list clears them', function () {
    $ensemble = Ensemble::factory()->create();
    $term = Term::factory()->create();
    $concert = make_term_date($term, $ensemble);
    $row = ['id' => $concert->id, 'start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00'];
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => [$row]])->assertSessionHasNoErrors();
    expect($concert->fresh()->is_concert)->toBeTrue();

    $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => [$row + ['type' => 'rehearsal']]])->assertSessionHasNoErrors();
    expect($concert->fresh()->is_concert)->toBeFalse();
});

test('a term date must end on or after its start', function () {
    $term = Term::factory()->create();
    $admin = make_user(UserRole::Admin);
    $dates = fn (string $end) => [['start_datetime' => '2026-01-05 19:00:00', 'end_datetime' => $end]];

    $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => $dates('2026-01-05 18:00:00')])
        ->assertSessionHasErrors(['term_dates.0.end_datetime' => 'A date must end on or after its start.']);
    $this->actingAs($admin)->post(route('terms.store'), ['name' => 'Spring', 'slug' => 'spring', 'term_dates' => $dates('2026-01-05 18:00:00')])
        ->assertSessionHasErrors('term_dates.0.end_datetime');
    expect(Term::where('slug', 'spring')->exists())->toBeFalse();

    $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => $dates('2026-01-05 19:00:00')])
        ->assertSessionHasNoErrors();
});

test('a date posted as separate date and time inputs is checked against its start', function () {
    $term = Term::factory()->create();
    $row = fn (string $endTime) => [[
        'start_datetime' => ['date' => '2026-01-05', 'time' => '19:00'],
        'end_datetime' => ['date' => '2026-01-05', 'time' => $endTime],
    ]];

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => $row('18:00')])
        ->assertSessionHasErrors('term_dates.0.end_datetime');
    $this->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => $row('21:00')])
        ->assertSessionHasNoErrors();
});

test('dates posted as one JSON field are cleaned like separate fields', function () {
    $term = Term::factory()->create();
    $post = fn (string $dates) => $this->actingAs(make_user(UserRole::Moderator))->from(route('terms.edit', $term))
        ->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => $dates]);

    $post(json_encode([[
        'name' => ' Concert ',
        'start_datetime' => ['date' => '2026-03-20', 'time' => '7:30pm'],
        'end_datetime' => ['date' => '2026-03-20', 'time' => '22:00'],
        'location_id' => '',
        'description' => '',
    ]]))->assertSessionHasNoErrors();
    $post('[not JSON')->assertSessionHasErrors('term_dates');

    $date = $term->term_dates()->sole();
    expect($date->name)->toBe('Concert')
        ->and($date->start_datetime->format('Y-m-d H:i'))->toBe('2026-03-20 19:30')
        ->and($date->location_id)->toBeNull()
        ->and($date->description)->toBeNull();
});

test('a term date id must belong to the term being edited', function () {
    $term = Term::factory()->create(['slug' => 'this-term']);
    $own = make_term_date($term);
    $archived = make_term_date($term);
    $archived->delete();
    $foreign = make_term_date(Term::factory()->create(['slug' => 'other-term']));
    $admin = make_user(UserRole::Admin);
    $row = fn (int $id) => ['id' => $id, 'start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00'];

    foreach ([$foreign->id, $archived->id, 999999] as $id) {
        $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => [$row($id)]])
            ->assertSessionHasErrors(['term_dates.0.id' => 'A date does not belong to this term.']);
    }
    expect($foreign->fresh()->start_datetime->format('Y-m-d'))->not->toBe('2026-03-20');

    $this->actingAs($admin)->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => [$row($own->id)]])
        ->assertSessionHasNoErrors();
});

test('a term can be created with no dates but cannot name existing ones', function () {
    $existing = make_term_date(Term::factory()->create(['slug' => 'other-term']));
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->post(route('terms.store'), ['name' => 'Summer', 'slug' => 'summer'])->assertSessionHasNoErrors();
    expect(Term::firstWhere('slug', 'summer')->term_dates)->toHaveCount(0);

    $this->actingAs($admin)->post(route('terms.store'), ['name' => 'Spring', 'slug' => 'spring', 'term_dates' => [
        ['id' => $existing->id, 'start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00'],
    ]])->assertSessionHasErrors('term_dates.0.id');
    expect(Term::where('slug', 'spring')->exists())->toBeFalse();
});

test('term date errors name the field readably', function () {
    $term = Term::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug, 'term_dates' => [
        ['start_datetime' => 'nonsense', 'end_datetime' => '2026-03-20 22:00:00', 'rehearsal_start_time' => '20:00', 'rehearsal_end_time' => '19:00'],
    ]]);

    $messages = session('errors')->all();
    expect(implode(' ', $messages))->toContain('start')->toContain('rehearsal end')->not->toContain('term_dates');
});

test('updating a term rejects term dates with missing or invalid fields', function () {
    $term = Term::factory()->create(['name' => 'Original']);
    $existing = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2026-01-05 19:00:00',
        'end_datetime' => '2026-01-05 21:00:00',
    ]);

    // Missing end_datetime.
    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('terms.update', $term), [
            'name' => 'Renamed',
            'slug' => $term->slug,
            'term_dates' => [
                ['start_datetime' => '2026-01-06 19:00:00'],
            ],
        ])
        ->assertSessionHasErrors('term_dates.0.end_datetime');

    // Concert ensemble that does not exist.
    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('terms.update', $term), [
            'name' => 'Renamed',
            'slug' => $term->slug,
            'term_dates' => [
                [
                    'start_datetime' => '2026-01-06 19:00:00',
                    'end_datetime' => '2026-01-06 21:00:00',
                    'ensemble_ids' => [999999],
                ],
            ],
        ])
        ->assertSessionHasErrors('term_dates.0.ensemble_ids.0');

    $term->refresh();
    expect($term->name)->toBe('Original');
    expect($term->term_dates->pluck('id')->all())->toBe([$existing->id]);
});

test('updating a term requires the moderator role', function () {
    $term = Term::factory()->create();

    $this->actingAs(make_user(UserRole::Member))
        ->patch(route('terms.update', $term), ['name' => 'New Name', 'slug' => $term->slug])
        ->assertForbidden();
});

test('a term can be soft deleted and restored', function () {
    $term = Term::factory()->create();
    $user = make_user(UserRole::Admin);

    $this->actingAs($user)->delete(route('terms.destroy', $term))->assertRedirect();
    expect(Term::find($term->id))->toBeNull();

    $this->actingAs($user)->patch(route('terms.restore', $term->id))->assertRedirect();
    expect(Term::find($term->id))->not->toBeNull();
});

test('archiving a term archives its dates and restoring it restores only those dates', function () {
    $term = Term::factory()->create();
    $kept = TermDate::factory()->for($term)->create();
    $archivedEarlier = TermDate::factory()->for($term)->create();
    $archivedEarlier->delete();
    $user = make_user(UserRole::Admin);

    $this->travel(1)->minutes();
    $this->actingAs($user)->delete(route('terms.destroy', $term))->assertRedirect();
    expect(TermDate::find($kept->id))->toBeNull();

    $this->actingAs($user)->patch(route('terms.restore', $term->id))->assertRedirect();
    expect(TermDate::find($kept->id))->not->toBeNull()
        ->and(TermDate::find($archivedEarlier->id))->toBeNull();
});

test('the terms index shows the friendly column labels', function () {
    Term::factory()->create();

    $response = $this->actingAs(make_user(UserRole::Admin))->get(route('terms.index'));

    $response->assertOk();
    $response->assertSee('Rehearsals');
    $response->assertSee('Concerts');
    $response->assertSee('First date');
    $response->assertSee('Last date');
});

test('the term show page renders with its dates', function () {
    $term = Term::factory()->create();
    TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2026-01-05 19:00:00',
        'end_datetime' => '2026-01-05 21:00:00',
    ]);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.show', $term))
        ->assertOk();
});

test('the term show page lists its dates in a table', function () {
    $ensemble = Ensemble::factory()->create();
    $setupGroup = SetupGroup::factory()->create();
    $term = Term::factory()->create();

    tap(TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2026-05-01 19:00:00',
        'end_datetime' => '2026-05-01 21:00:00',
        'setup_group_id' => $setupGroup->id,
    ]), fn (TermDate $termDate) => $termDate->concert_ensembles()->attach($ensemble));
    TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2026-05-08 19:00:00',
        'end_datetime' => '2026-05-08 21:00:00',
    ]);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.show', $term))
        ->assertOk()
        ->assertSee('card-table', false)
        ->assertSee('<th>Date</th>', false)
        ->assertSee('<th>Time</th>', false)
        ->assertSee('Setup group')
        ->assertSee('Van driver')
        ->assertSee('Concert')
        ->assertSee('Rehearsal')
        ->assertSee('19:00–21:00')
        ->assertDontSee('Send attendance list');
});

test('the upcoming rehearsals page collapses all but the latest email into an accordion', function () {
    $termDate = TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => '2026-05-01 19:00:00',
        'end_datetime' => '2026-05-01 21:00:00',
    ]);

    // An older log and a newer one; email_logs() returns latest first.
    $older = EmailLog::create([
        'term_date_id' => $termDate->id,
        'mailable_class' => AttendanceListMail::class,
        'subject' => 'Older attendance list',
        'status' => EmailStatus::Sent,
    ]);
    $older->forceFill(['created_at' => now()->subDay()])->save();
    EmailLog::create([
        'term_date_id' => $termDate->id,
        'mailable_class' => AttendanceListMail::class,
        'subject' => 'Newer attendance list',
        'status' => EmailStatus::Sent,
    ]);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('attendance.register.index', ['past' => 1]))
        ->assertOk()
        ->assertSee('Newer attendance list')
        ->assertSee('Older attendance list')
        ->assertSee('Show 1 earlier')
        ->assertSee('email-history-'.$termDate->id, false);
});

test('creating a term persists the setup group and van driver on its dates', function () {
    $setupGroup = SetupGroup::factory()->create();
    $driver = make_user(UserRole::Member);

    $this->actingAs(make_user(UserRole::Admin))->post(route('terms.store'), [
        'name' => 'Autumn 2026',
        'slug' => 'autumn-2026',
        'term_dates' => [
            [
                'start_datetime' => '2026-09-05 19:00:00',
                'end_datetime' => '2026-09-05 21:00:00',
                'setup_group_id' => $setupGroup->id,
                'van_driver_id' => $driver->id,
            ],
        ],
    ])->assertRedirect();

    $termDate = Term::where('slug', 'autumn-2026')->first()->term_dates->first();
    expect($termDate->setup_group_id)->toBe($setupGroup->id);
    expect($termDate->van_driver_id)->toBe($driver->id);
});

test('updating a term persists the setup group and van driver on its dates', function () {
    $term = Term::factory()->create();
    $setupGroup = SetupGroup::factory()->create();
    $driver = make_user(UserRole::Member);

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [
            [
                'start_datetime' => '2026-09-05 19:00:00',
                'end_datetime' => '2026-09-05 21:00:00',
                'setup_group_id' => $setupGroup->id,
                'van_driver_id' => $driver->id,
            ],
        ],
    ])->assertRedirect();

    $termDate = $term->fresh()->term_dates->first();
    expect($termDate->setup_group_id)->toBe($setupGroup->id);
    expect($termDate->van_driver_id)->toBe($driver->id);
});

test('creating a term rejects an unknown setup group or van driver', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('terms.store'), [
            'name' => 'Bad Term',
            'slug' => 'bad-term',
            'term_dates' => [
                [
                    'start_datetime' => '2026-09-05 19:00:00',
                    'end_datetime' => '2026-09-05 21:00:00',
                    'setup_group_id' => 999999,
                    'van_driver_id' => 999999,
                ],
            ],
        ])
        ->assertSessionHasErrors(['term_dates.0.setup_group_id', 'term_dates.0.van_driver_id']);

    expect(Term::where('slug', 'bad-term')->exists())->toBeFalse();
});

test('the term edit form renders the setup group, van driver and row template', function () {
    $term = Term::factory()->create();
    SetupGroup::factory()->create();

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.edit', $term))
        ->assertOk()
        ->assertSee('Setup group')
        ->assertSee('Van driver override')
        ->assertSee('term-date-row-template', false);
});

test('a term slug rejects characters that are unsafe in a URL', function () {
    $term = Term::factory()->create(['slug' => '2025/26']);
    $error = ['slug' => 'The slug may only contain lowercase letters, numbers, hyphens and underscores.'];

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('terms.store'), ['name' => '2026/27', 'slug' => '2026/27'])
        ->assertSessionHasErrors($error);
    $this->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => $term->slug])
        ->assertSessionHasErrors($error);
    expect(Term::where('slug', '2026/27')->exists())->toBeFalse();

    $this->patch(route('terms.update', $term), ['name' => $term->name, 'slug' => '2025-26'])
        ->assertSessionHasNoErrors();
});

test('a term cannot be renamed to another term\'s slug but may keep its own', function () {
    Term::factory()->create(['slug' => 'autumn-2026']);
    $term = Term::factory()->create(['slug' => 'spring-2027']);
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)
        ->patch(route('terms.update', $term), ['name' => 'Spring', 'slug' => 'autumn-2026'])
        ->assertSessionHasErrors('slug');
    expect($term->fresh()->slug)->toBe('spring-2027');

    $this->actingAs($admin)
        ->patch(route('terms.update', $term), ['name' => 'Spring', 'slug' => 'spring-2027', 'term_dates' => [
            ['start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00'],
        ]])
        ->assertSessionHasNoErrors();
});

test('the term form labels each date\'s empty location with the term\'s default and offers to add one', function () {
    $term = Term::factory()->create(['location_id' => Location::factory()->create(['name' => 'Church Hall'])->id]);
    make_term_date($term);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.edit', $term))
        ->assertOk()
        ->assertSee('Default: Church Hall')
        ->assertSee('<option value="new">Add new location…</option>', false)
        ->assertSee('id="modal-add-location"', false);
});

test('the term form collapses saved dates, offers repeating dates and ticks concert ensembles', function () {
    $ensemble = Ensemble::factory()->create(['name' => 'Wind Band']);
    $termDate = make_term_date(null, $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.edit', $termDate->term))
        ->assertOk()
        ->assertSee('Add repeating dates')
        ->assertSee('class="card-body collapse term-date-body border-top"', false)
        ->assertSee('class="form-selectgroup-input" name="term_dates[0][ensemble_ids][]" type="checkbox" value="'.$ensemble->id.'" data-initial="1" checked', false)
        ->assertDontSee('id="id" name="id"', false);
});

test('the new term page is headed as a new term', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('terms.create'))
        ->assertOk()
        ->assertSee('<h1 class="my-0 font-bold">New term</h1>', false)
        ->assertDontSee('Edit term:');
});

test('the migration archives live dates of archived terms so restoring the term brings them back', function () {
    $term = Term::factory()->create();
    $hanging = TermDate::factory()->for($term)->create();
    $live = TermDate::factory()->create();
    Term::withoutEvents(fn () => $term->delete());

    (require database_path('migrations/2026_11_26_000000_archive_dates_of_archived_terms.php'))->up();

    expect(TermDate::find($hanging->id))->toBeNull()
        ->and(TermDate::find($live->id))->not->toBeNull();

    $term->fresh()->restore();
    expect(TermDate::find($hanging->id))->not->toBeNull();
});

test('the term form keeps a removed date marked removed when it is shown again after an error', function () {
    $term = Term::factory()->create();
    $date = make_term_date($term);

    $this->actingAs(make_user(UserRole::Admin))
        ->withSession(['_old_input' => ['name' => $term->name, 'term_dates' => [['id' => $date->id, 'deleted' => '1']]]])
        ->get(route('terms.edit', $term))
        ->assertOk()
        ->assertSee('data-removed="1"', false)
        ->assertSee('name="term_dates[0][deleted]"', false)
        ->assertSee($date->start_datetime->format('Y-m-d'), false);
});
