<?php

use App\Enums\UserRole;
use App\Features\TermDateFormHelp;
use App\Models\Ensemble;
use App\Models\Term;
use Laravel\Pennant\Feature;

function turn_on_term_date_form_help(): void
{
    config(['app.readererer_feature_flags' => [TermDateFormHelp::class => ['enabled' => true]]]);
    Feature::flushCache();
}

test('the term form gets the dates of other terms with the ensembles each applies to', function () {
    turn_on_term_date_form_help();
    [$wind, $brass] = Ensemble::factory()->count(2)->create()->all();
    $term = Term::factory()->create();
    make_term_date($term);
    $other = Term::factory()->create(['name' => 'Spring']);
    $concert = make_term_date($other, $brass);
    $rehearsal = make_term_date($other);
    $rehearsal->excluded_ensembles()->attach($wind);
    make_term_date(Term::factory()->create())->update(['start_datetime' => now()->subYears(2), 'end_datetime' => now()->subYears(2)->addHour()]);

    $overlaps = $this->actingAs(make_user(UserRole::Admin))->get(route('terms.edit', $term))->assertOk()->viewData('overlap_dates');

    expect($overlaps['ensembles'])->toEqualCanonicalizing([$wind->id, $brass->id])
        ->and(collect($overlaps['dates'])->pluck('ensembles')->all())->toBe([[$brass->id], [$brass->id]])
        ->and($overlaps['dates'][0])->toMatchArray([
            'start' => $concert->start_datetime->format('Y-m-d\TH:i'),
            'end' => $concert->end_datetime->format('Y-m-d\TH:i'),
            'label' => $concert->full_name.' in Spring',
        ]);
});

test('the new term form compares with every term and the form gets nothing while the flag is off', function () {
    make_term_date();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('terms.create'))->assertViewHas('overlap_dates', null)->assertDontSee('data-overlap-dates', false);

    turn_on_term_date_form_help();
    expect($this->actingAs($admin)->get(route('terms.create'))->viewData('overlap_dates')['dates'])->toHaveCount(1);
});
