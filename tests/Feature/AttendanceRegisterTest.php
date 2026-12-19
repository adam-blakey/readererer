<?php

use App\Enums\AttendanceStatus;
use App\Enums\RegisterStatus;
use App\Enums\UserRole;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\RegisterEntry;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;

test('the register index requires moderator or above', function () {
    $url = route('attendance.register.index');

    $this->get($url)->assertRedirectContains('/login?redirect=');
    $this->actingAs(make_user(UserRole::Ensemble))->get($url)->assertForbidden();
    $this->actingAs(make_user(UserRole::Member))->get($url)->assertForbidden();
    $this->actingAs(make_user(UserRole::Moderator))->get($url)->assertOk();
    $this->actingAs(make_user(UserRole::Admin))->get($url)->assertOk();
});

test('the register for a date requires moderator or above', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());
    $url = route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]);

    $this->get($url)->assertRedirectContains('/login?redirect=');

    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);
    $this->actingAs($member)->get($url)->assertForbidden();

    $this->actingAs(make_user(UserRole::Moderator))->get($url)->assertOk();
    $this->actingAs(make_user(UserRole::Admin))->get($url)->assertOk();
});

test('the register lists ensemble members who have an instrument family', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $playingMember = make_user(UserRole::Member);
    join_ensemble($playingMember, $ensemble);

    $memberWithoutInstrument = make_user(UserRole::Member);
    join_ensemble_without_instrument($memberWithoutInstrument, $ensemble);

    $outsider = make_user(UserRole::Member);
    join_ensemble($outsider, Ensemble::factory()->create());

    $response = $this->actingAs(make_user(UserRole::Moderator))
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]));

    $response->assertOk();
    expect($response->viewData('members')->pluck('id')->all())->toBe([$playingMember->id]);
});

test('another ensemble concert has no register for this ensemble', function () {
    $ensemble = Ensemble::factory()->create();
    $otherEnsemble = Ensemble::factory()->create();
    $term = Term::factory()->create();

    $concert = make_term_date($term, $otherEnsemble);
    $rehearsal = make_term_date($term);
    $ownConcert = make_term_date($term, $ensemble);

    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $concert->id]))
        ->assertNotFound();

    $this->actingAs($moderator)
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $rehearsal->id]))
        ->assertOk();
    $this->actingAs($moderator)
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $ownConcert->id]))
        ->assertOk();
});

test('taking the register records who was present', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $present = make_user(UserRole::Member);
    $absent = make_user(UserRole::Member);
    join_ensemble($present, $ensemble);
    join_ensemble($absent, $ensemble);

    $moderator = make_user(UserRole::Moderator);

    $response = $this->actingAs($moderator)->post(
        route('attendance.register.store', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]),
        [
            'status' => [
                $present->id => RegisterStatus::Present->value,
                $absent->id => RegisterStatus::Absent->value,
            ],
            'notes' => [
                $absent->id => 'Sent apologies',
            ],
        ]
    );

    $response->assertRedirect();

    expect(RegisterEntry::count())->toBe(2);

    $presentEntry = RegisterEntry::where('user_id', $present->id)->first();
    expect($presentEntry->status)->toBe(RegisterStatus::Present);
    expect($presentEntry->term_date_id)->toBe($termDate->id);
    expect($presentEntry->ensemble_id)->toBe($ensemble->id);
    expect($presentEntry->marked_by_user_id)->toBe($moderator->id);
    expect($presentEntry->notes)->toBeNull();

    $absentEntry = RegisterEntry::where('user_id', $absent->id)->first();
    expect($absentEntry->status)->toBe(RegisterStatus::Absent);
    expect($absentEntry->notes)->toBe('Sent apologies');
});

test('re-taking the register updates the existing entry rather than adding another', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $url = route('attendance.register.store', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]);
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)->post($url, ['status' => [$member->id => RegisterStatus::Absent->value]]);
    $this->actingAs($moderator)->post($url, ['status' => [$member->id => RegisterStatus::Late->value]]);

    expect(RegisterEntry::count())->toBe(1);
    expect(RegisterEntry::first()->status)->toBe(RegisterStatus::Late);
});

test('clearing a member back to unmarked removes their entry', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $url = route('attendance.register.store', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]);
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)->post($url, ['status' => [$member->id => RegisterStatus::Present->value]]);
    expect(RegisterEntry::count())->toBe(1);

    $this->actingAs($moderator)->post($url, ['status' => [$member->id => RegisterStatus::Unmarked->value]]);
    expect(RegisterEntry::count())->toBe(0);

    // A note on its own is still worth keeping.
    $this->actingAs($moderator)->post($url, [
        'status' => [$member->id => RegisterStatus::Unmarked->value],
        'notes' => [$member->id => 'Arrived after the break'],
    ]);
    expect(RegisterEntry::count())->toBe(1);
    expect(RegisterEntry::first()->notes)->toBe('Arrived after the break');
});

test('statuses submitted for someone outside the ensemble are ignored', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $outsider = make_user(UserRole::Member);
    join_ensemble($outsider, Ensemble::factory()->create());

    $this->actingAs(make_user(UserRole::Moderator))->post(
        route('attendance.register.store', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]),
        ['status' => [$outsider->id => RegisterStatus::Present->value]]
    );

    expect(RegisterEntry::count())->toBe(0);
});

test('an unknown status is rejected', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $this->actingAs(make_user(UserRole::Moderator))
        ->post(
            route('attendance.register.store', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]),
            ['status' => [$member->id => 99]]
        )
        ->assertSessionHasErrors('status.'.$member->id);

    expect(RegisterEntry::count())->toBe(0);
});

test('the index lists each date with a link to the registers that apply to it', function () {
    $ensemble = Ensemble::factory()->create();
    $otherEnsemble = Ensemble::factory()->create();
    $term = Term::factory()->create();

    $rehearsal = make_term_date($term);
    $concert = make_term_date($term, $ensemble);

    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    RegisterEntry::create([
        'user_id' => $member->id,
        'term_date_id' => $rehearsal->id,
        'ensemble_id' => $ensemble->id,
        'status' => RegisterStatus::Present,
        'marked_by_user_id' => make_user(UserRole::Moderator)->id,
    ]);

    $response = $this->actingAs(make_user(UserRole::Admin))->get(route('attendance.register.index'));

    $response->assertOk();
    $response->assertSee(route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $rehearsal]), false);
    $response->assertSee(route('attendance.register.show', ['ensemble' => $otherEnsemble, 'termDate' => $rehearsal]), false);
    $response->assertSee(route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $concert]), false);
    $response->assertDontSee(route('attendance.register.show', ['ensemble' => $otherEnsemble, 'termDate' => $concert]), false);
    $response->assertSee('1 present');
});

test('the index links each date to the polls of the ensembles it applies to', function () {
    $ensemble = Ensemble::factory()->create();
    $otherEnsemble = Ensemble::factory()->create();
    $term = Term::factory()->create();
    make_term_date($term, $ensemble);

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('attendance.register.index'))
        ->assertOk()
        ->assertSee('Upcoming rehearsals')
        ->assertSee(route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term]), false)
        ->assertDontSee(route('attendance.poll.show', ['ensemble' => $otherEnsemble, 'term' => $term]), false)
        ->assertSee('View poll');
});

test('moderators can view the index but not use the email actions', function () {
    $termDate = make_term_date(Term::factory()->create());
    $termDate->update([
        'setup_group_id' => SetupGroup::factory()->create()->id,
        'van_driver_id' => make_user()->id,
    ]);
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)
        ->get(route('attendance.register.index'))
        ->assertOk()
        ->assertSee($termDate->date_label)
        ->assertDontSee(route('term-dates.send-attendance-list', $termDate), false)
        ->assertDontSee(route('term-dates.send-setup-reminder', $termDate), false)
        ->assertDontSee(route('term-dates.send-van-driver-reminder', $termDate), false);

    $this->actingAs($moderator)->post(route('term-dates.send-attendance-list', $termDate))->assertForbidden();
    $this->actingAs($moderator)->post(route('term-dates.send-setup-reminder', $termDate))->assertForbidden();
    $this->actingAs($moderator)->post(route('term-dates.send-van-driver-reminder', $termDate))->assertForbidden();
});

test('a register that has been taken shows its members and their notes', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);
    $moderator = make_user(UserRole::Moderator);

    RegisterEntry::create([
        'user_id' => $member->id,
        'term_date_id' => $termDate->id,
        'ensemble_id' => $ensemble->id,
        'status' => RegisterStatus::Late,
        'notes' => 'Held up in traffic',
        'marked_by_user_id' => $moderator->id,
    ]);

    $response = $this->actingAs($moderator)
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]));

    $response->assertOk();
    $response->assertSee($member->name);
    $response->assertSee('Held up in traffic');
    $response->assertSee('Late: 1');
    $response->assertSee('Present: 0');
});

test('the register totals count entries by member, not by entry id', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());
    $moderator = make_user(UserRole::Moderator);

    $members = collect(range(1, 3))->map(function () use ($ensemble) {
        $member = make_user(UserRole::Member);
        join_ensemble($member, $ensemble);

        return $member;
    });

    $otherDate = make_term_date(Term::factory()->create());
    foreach (range(1, 5) as $i) {
        RegisterEntry::create(['user_id' => $moderator->id, 'term_date_id' => $otherDate->id, 'ensemble_id' => Ensemble::factory()->create()->id, 'status' => RegisterStatus::Present, 'marked_by_user_id' => $moderator->id]);
    }

    foreach ($members as $member) {
        RegisterEntry::create(['user_id' => $member->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => RegisterStatus::Present, 'marked_by_user_id' => $moderator->id]);
    }

    $this->actingAs($moderator)
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]))
        ->assertSee('Present: 3')
        ->assertSee('Not marked: 0');
});

test('the register shows what each member said on the poll', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());

    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);

    $moderator = make_user(UserRole::Moderator);

    Attendance::create([
        'user_id' => $member->id,
        'term_date_id' => $termDate->id,
        'ensemble_id' => $ensemble->id,
        'status' => AttendanceStatus::NotAttending,
        'edit_user_id' => $moderator->id,
        'edit_ip' => '127.0.0.1',
    ]);

    // The most recent poll answer is the one that counts.
    Attendance::create([
        'user_id' => $member->id,
        'term_date_id' => $termDate->id,
        'ensemble_id' => $ensemble->id,
        'status' => AttendanceStatus::Attending,
        'edit_user_id' => $moderator->id,
        'edit_ip' => '127.0.0.1',
    ]);

    $response = $this->actingAs($moderator)
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]));

    $response->assertOk();
    expect($response->viewData('polled_statuses')->get($member->id))->toBe(AttendanceStatus::Attending);
});

test('a concert for two ensembles is on the poll and register of each and not of a third', function () {
    [$wind, $brass, $strings] = Ensemble::factory()->count(3)->create()->all();
    $term = Term::factory()->create();
    $concert = make_term_date($term, $wind, $brass);
    make_term_date($term);

    $admin = make_user(UserRole::Admin);

    foreach ([$wind, $brass] as $ensemble) {
        $this->actingAs($admin)
            ->get(route('attendance.poll.show', ['ensemble' => $ensemble->slug, 'term' => $term->slug]))
            ->assertOk()
            ->assertViewHas('term_dates', fn ($termDates) => $termDates->contains($concert));
        $this->actingAs($admin)
            ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $concert->id]))
            ->assertOk();
    }

    $this->actingAs($admin)
        ->get(route('attendance.poll.show', ['ensemble' => $strings->slug, 'term' => $term->slug]))
        ->assertOk()
        ->assertViewHas('term_dates', fn ($termDates) => ! $termDates->contains($concert));
    $this->actingAs($admin)
        ->get(route('attendance.register.show', ['ensemble' => $strings->slug, 'termDate' => $concert->id]))
        ->assertNotFound();
});

test('the index lists dates that have not ended soonest first and past dates behind a button', function () {
    $term = Term::factory()->create();
    $dates = collect(['-2 weeks', '-1 week', '+1 week', '+2 weeks'])->map(fn ($start) => TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => now()->modify($start),
        'end_datetime' => now()->modify($start)->addHours(2),
    ]));
    $this->actingAs(make_user(UserRole::Admin));

    $this->get(route('attendance.register.index'))
        ->assertSeeInOrder([$dates[2]->date_label, $dates[3]->date_label])
        ->assertDontSee($dates[0]->date_label)
        ->assertSee(route('attendance.register.index', ['past' => 1]), false);

    $this->get(route('attendance.register.index', ['past' => 1]))
        ->assertSee('class="nav-link active" href="'.route('attendance.register.index', ['past' => 1]).'"', false)
        ->assertSeeInOrder([$dates[1]->date_label, $dates[0]->date_label])
        ->assertDontSee($dates[2]->date_label);
});

test('filling the register from the poll marks deps present with a note and assumes unanswered members attend when the site does', function (bool $assume, string $unanswered) {
    config(['app.readererer_assume_attending' => $assume, 'app.readererer_depping' => true]);

    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());
    $moderator = make_user(UserRole::Moderator);

    $silent = make_user(UserRole::Member);
    $depping = make_user(UserRole::Member);
    join_ensemble($silent, $ensemble);
    join_ensemble($depping, $ensemble);

    Attendance::create([
        'user_id' => $depping->id,
        'term_date_id' => $termDate->id,
        'ensemble_id' => $ensemble->id,
        'status' => AttendanceStatus::Depping,
        'dep_name' => 'Jo Bloggs',
        'edit_user_id' => $moderator->id,
        'edit_ip' => '127.0.0.1',
    ]);

    $this->actingAs($moderator)
        ->get(route('attendance.register.show', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id, 'sortby' => 'first_name']))
        ->assertOk()
        ->assertSee('<tr data-poll-status="'.RegisterStatus::Present->value.'"  data-poll-note="Dep: Jo Bloggs" >', false)
        ->assertSee('<tr data-poll-status="'.$unanswered.'" >', false);
})->with([
    'assuming attendance' => [true, (string) RegisterStatus::Present->value],
    'not assuming attendance' => [false, (string) RegisterStatus::Unmarked->value],
]);

test('saving the register again only credits the moderator for rows that changed', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());
    $unchanged = make_user(UserRole::Member);
    $changed = make_user(UserRole::Member);
    join_ensemble($unchanged, $ensemble);
    join_ensemble($changed, $ensemble);
    $first = make_user(UserRole::Moderator);
    $second = make_user(UserRole::Moderator);
    $url = route('attendance.register.store', ['ensemble' => $ensemble->slug, 'termDate' => $termDate->id]);

    $this->actingAs($first)->post($url, [
        'status' => [$unchanged->id => RegisterStatus::Present->value, $changed->id => RegisterStatus::Present->value],
        'notes' => [$unchanged->id => 'On time'],
    ]);
    $this->actingAs($second)->post($url, [
        'status' => [$unchanged->id => RegisterStatus::Present->value, $changed->id => RegisterStatus::Late->value],
        'notes' => [$unchanged->id => 'On time'],
    ]);

    expect(RegisterEntry::where('user_id', $unchanged->id)->first()->marked_by_user_id)->toBe($first->id)
        ->and(RegisterEntry::where('user_id', $changed->id)->first()->marked_by_user_id)->toBe($second->id);

    $this->actingAs($second)->post($url, [
        'status' => [$unchanged->id => RegisterStatus::Present->value],
        'notes' => [$unchanged->id => 'Left early'],
    ]);

    expect(RegisterEntry::where('user_id', $unchanged->id)->first()->marked_by_user_id)->toBe($second->id);
});
