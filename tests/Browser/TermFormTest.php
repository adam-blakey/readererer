<?php

use App\Enums\UserRole;
use App\Features\TermDateFormHelp;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;

test('repeating dates are added to the term form and a removed date is deleted on save', function () {

    $term = Term::factory()->create();
    make_term_date($term);

    $this->actingAs(make_user(UserRole::Admin));

    visit(route('terms.edit', $term, absolute: false))
        ->assertCount('#term-dates-list .term-date-row', 1)
        ->assertNotPresent('#term-dates-list .term-date-body.show')
        ->click('button[aria-controls="repeat-dates-panel"]')
        ->fill('#repeat-first', '2027-01-06')
        ->fill('#repeat-last', '2027-01-20')
        ->fill('#repeat-start', '19:30')
        ->fill('#repeat-end', '21:30')
        ->click('#repeat-dates-panel button[type="submit"]')
        ->assertCount('#term-dates-list .term-date-row', 4)
        ->assertSee('Wed, 13 Jan 2027, 19:30–21:30')
        ->click('#term-dates-list .term-date-row:first-child .remove-term-date')
        ->assertSee('Removed when you save')
        ->click('button[form="term-edit-form"]')
        ->assertPathIs(route('terms.show', $term, absolute: false))
        ->assertNoJavaScriptErrors();

    expect($term->term_dates()->orderBy('start_datetime')->get()->map(fn ($date) => $date->start_datetime->format('Y-m-d H:i'))->all())
        ->toBe(['2027-01-06 19:30', '2027-01-13 19:30', '2027-01-20 19:30']);
});

test('repeating dates take the setup groups in turn from the one chosen', function () {
    config(['app.readererer_setup_groups' => true]);

    $groups = collect(['Group 1', 'Group 2', 'Group 3'])->map(fn (string $name) => SetupGroup::factory()->create(['name' => $name]));
    $term = Term::factory()->create();

    $this->actingAs(make_user(UserRole::Admin));

    visit(route('terms.edit', $term, absolute: false))
        ->click('button[aria-controls="repeat-dates-panel"]')
        ->fill('#repeat-first', '2027-01-06')
        ->fill('#repeat-last', '2027-01-27')
        ->fill('#repeat-start', '19:30')
        ->fill('#repeat-end', '21:30')
        ->select('#repeat-setup-group', (string) $groups[1]->id)
        ->click('#repeat-dates-panel button[type="submit"]')
        ->click('button[form="term-edit-form"]')
        ->assertPathIs(route('terms.show', $term, absolute: false))
        ->assertNoJavaScriptErrors();

    expect($term->term_dates()->orderBy('start_datetime')->pluck('setup_group_id')->all())
        ->toBe([$groups[1]->id, $groups[2]->id, $groups[0]->id, $groups[1]->id]);
});

test('a new date\'s end date follows its start date until it is changed', function () {
    config(['app.readererer_feature_flags.'.TermDateFormHelp::class => ['enabled' => true]]);
    $term = Term::factory()->create();

    $this->actingAs(make_user(UserRole::Admin));

    visit(route('terms.edit', $term, absolute: false))
        ->click('#add-term-date')
        ->fill('[name="term_dates[0][start_datetime][date]"]', '2027-02-03')
        ->assertValue('[name="term_dates[0][end_datetime][date]"]', '2027-02-03')
        ->fill('[name="term_dates[0][start_datetime][date]"]', '2027-02-10')
        ->assertValue('[name="term_dates[0][end_datetime][date]"]', '2027-02-10')
        ->fill('[name="term_dates[0][end_datetime][date]"]', '2027-02-11')
        ->fill('[name="term_dates[0][start_datetime][date]"]', '2027-02-09')
        ->assertValue('[name="term_dates[0][end_datetime][date]"]', '2027-02-11')
        ->assertNoJavaScriptErrors();
});

test('a date that overlaps another date for the same ensemble is flagged', function () {
    config(['app.readererer_feature_flags.'.TermDateFormHelp::class => ['enabled' => true]]);
    [$wind, $brass] = Ensemble::factory()->count(2)->create()->all();
    make_term_date(Term::factory()->create(['name' => 'Spring']), $brass)
        ->update(['start_datetime' => '2027-02-03 19:00', 'end_datetime' => '2027-02-03 21:00']);
    $term = Term::factory()->create();

    $this->actingAs(make_user(UserRole::Admin));

    visit(route('terms.edit', $term, absolute: false))
        ->click('#add-term-date')
        ->fill('[name="term_dates[0][start_datetime][date]"]', '2027-02-03')
        ->fill('[name="term_dates[0][start_datetime][time]"]', '20:00')
        ->fill('[name="term_dates[0][end_datetime][time]"]', '22:00')
        ->assertVisible('#term-dates-list .term-date-overlap')
        ->assertSee('in Spring for the same ensemble.')
        ->click('[name="term_dates[0][type]"][value="concert"]')
        ->click('label:has([name="term_dates[0][ensemble_ids][]"][value="'.$wind->id.'"])')
        ->assertMissing('#term-dates-list .term-date-overlap')
        ->fill('[name="term_dates[0][start_datetime][time]"]', '21:00')
        ->click('label:has([name="term_dates[0][ensemble_ids][]"][value="'.$brass->id.'"])')
        ->assertMissing('#term-dates-list .term-date-overlap')
        ->assertNoJavaScriptErrors();
});

test('a term with more fields than PHP accepts keeps every date when it is saved or refused', function () {
    Ensemble::factory()->count(3)->create();
    $term = Term::factory()->create();
    foreach (range(1, 50) as $day) {
        TermDate::factory()->create(['term_id' => $term->id, 'start_datetime' => now()->addDays($day)->setTime(19, 30), 'end_datetime' => now()->addDays($day)->setTime(21, 30), 'description' => 'Bring stands']);
    }
    $this->actingAs(make_user(UserRole::Admin));

    visit(route('terms.edit', $term, absolute: false))
        ->click('#term-dates-list .term-date-row:last-child .term-date-toggle')
        ->fill('[name="term_dates[49][name]"]', 'Last concert')
        ->fill('[name="term_dates[49][end_datetime][time]"]', '18:00')
        ->click('button[form="term-edit-form"]')
        ->assertSee('A date must end on or after its start.')
        ->assertCount('#term-dates-list .term-date-row', 50)
        ->assertValue('[name="term_dates[49][name]"]', 'Last concert')
        ->fill('[name="term_dates[49][end_datetime][time]"]', '22:00')
        ->click('button[form="term-edit-form"]')
        ->assertPathIs(route('terms.show', $term, absolute: false))
        ->assertNoJavaScriptErrors();

    $dates = $term->term_dates()->orderBy('start_datetime')->get();
    expect($dates)->toHaveCount(50)
        ->and($dates->last()->name)->toBe('Last concert')
        ->and($dates->last()->end_datetime->format('H:i'))->toBe('22:00')
        ->and($dates->where('description', 'Bring stands'))->toHaveCount(50);
});
