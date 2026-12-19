<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\Term;
use App\Models\TermDate;

test('the poll and the term form show the same times in a browser in another timezone', function () {
    $ensemble = Ensemble::factory()->create();
    $term = Term::factory()->create();
    $termDate = TermDate::forceCreate([
        'term_id' => $term->id,
        'start_datetime' => '2027-03-28 19:30',
        'end_datetime' => '2027-03-28 21:30',
    ]);

    make_user(UserRole::Member)->ensembles()->attach($ensemble->id, ['instrument_family_id' => InstrumentFamily::factory()->create()->id]);

    $this->actingAs(make_user(UserRole::Admin));

    visit(route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term], absolute: false))
        ->withTimezone('Pacific/Auckland')
        ->assertSeeIn("[data-term-date=\"{$termDate->id}\"]", 'Mar')
        ->assertSeeIn("[data-term-date=\"{$termDate->id}\"]", '28')
        ->assertSeeIn("[data-term-date=\"{$termDate->id}\"]", '19:30')
        ->assertSeeIn("[data-term-date=\"{$termDate->id}\"]", '21:30')
        ->assertNoJavaScriptErrors();

    visit(route('terms.edit', $term, absolute: false))
        ->withTimezone('Pacific/Auckland')
        ->assertValue('[name="term_dates[0][start_datetime][date]"]', '2027-03-28')
        ->assertValue('[name="term_dates[0][start_datetime][time]"]', '19:30')
        ->assertValue('[name="term_dates[0][end_datetime][time]"]', '21:30')
        ->assertNoJavaScriptErrors();
});
