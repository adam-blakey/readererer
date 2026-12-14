<?php

use App\Enums\UserRole;
use App\Features\RehearsalEnsembles;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\TermDate;
use Laravel\Pennant\Feature;

beforeEach(function () {
    config(['app.readererer_feature_flags' => [RehearsalEnsembles::class => ['enabled' => true]]]);
    Feature::flushCache();
});

function save_rehearsal(Term $term, TermDate $date, array $row)
{
    return test()->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [['id' => $date->id, 'start_datetime' => '2026-03-20 19:30:00', 'end_datetime' => '2026-03-20 22:00:00', ...$row]],
    ]);
}

test('unticking an ensemble leaves it out of the rehearsal, keeping ensembles not on the form', function () {
    [$wind, $brass, $hidden] = Ensemble::factory()->count(3)->create()->all();
    $term = Term::factory()->create();
    $rehearsal = make_term_date($term);
    $rehearsal->excluded_ensembles()->attach($hidden);

    save_rehearsal($term, $rehearsal, ['rehearsal_ensemble_options' => [$wind->id, $brass->id], 'rehearsal_ensemble_ids' => [$wind->id]])
        ->assertRedirect(route('terms.show', $term));

    expect($rehearsal->excluded_ensembles()->pluck('ensembles.id')->sort()->values()->all())->toBe(collect([$brass->id, $hidden->id])->sort()->values()->all());

    $rehearsal->refresh();
    expect($rehearsal->appliesToEnsemble($wind))->toBeTrue();
    expect($rehearsal->appliesToEnsemble($brass))->toBeFalse();
    expect($rehearsal->rehearsal_type_label)->toContain($brass->short_label);
    expect(TermDate::forEnsembles([$brass->id])->exists())->toBeFalse();
    expect(TermDate::forEnsembles([$wind->id, $brass->id])->exists())->toBeTrue();
});

test('a rehearsal must keep at least one ensemble, unless it is a concert, which leaves none out', function () {
    [$wind, $brass] = Ensemble::factory()->count(2)->create()->all();
    $term = Term::factory()->create();
    $date = make_term_date($term);
    $date->excluded_ensembles()->attach($brass);

    save_rehearsal($term, $date, ['rehearsal_ensemble_options' => [$wind->id, $brass->id]])
        ->assertSessionHasErrors('term_dates.0.rehearsal_ensemble_ids');

    save_rehearsal($term, $date, ['ensemble_ids' => [$wind->id], 'rehearsal_ensemble_options' => [$wind->id, $brass->id]])
        ->assertSessionHasNoErrors();

    expect($date->excluded_ensembles()->exists())->toBeFalse();
});

test('a date is either a rehearsal or a concert, whichever ensembles are ticked', function () {
    [$wind, $brass] = Ensemble::factory()->count(2)->create()->all();
    $term = Term::factory()->create();
    $date = make_term_date($term, $wind);

    save_rehearsal($term, $date, ['type' => 'concert', 'rehearsal_ensemble_options' => [$wind->id, $brass->id], 'rehearsal_ensemble_ids' => [$wind->id]])
        ->assertSessionHasErrors('term_dates.0.ensemble_ids');

    save_rehearsal($term, $date, ['type' => 'rehearsal', 'ensemble_ids' => [$wind->id], 'rehearsal_ensemble_options' => [$wind->id, $brass->id], 'rehearsal_ensemble_ids' => [$wind->id]])
        ->assertSessionHasNoErrors();

    $date->refresh();
    expect($date->is_concert)->toBeFalse();
    expect($date->excluded_ensembles->modelKeys())->toBe([$brass->id]);

    save_rehearsal($term, $date, ['type' => 'concert', 'ensemble_ids' => [$brass->id], 'rehearsal_ensemble_options' => [$wind->id, $brass->id]])
        ->assertSessionHasNoErrors();

    $date->refresh();
    expect($date->concert_ensembles->modelKeys())->toBe([$brass->id]);
    expect($date->excluded_ensembles)->toBeEmpty();
});

test('the form unticks left-out ensembles, and with the flag off neither the form nor the dates use them', function () {
    [$wind, $brass] = Ensemble::factory()->count(2)->create()->all();
    $term = Term::factory()->create();
    $rehearsal = make_term_date($term);
    $rehearsal->excluded_ensembles()->attach($brass);

    $this->actingAs(make_user(UserRole::Admin))->get(route('terms.edit', $term))
        ->assertSee('name="term_dates[0][rehearsal_ensemble_ids][]" type="checkbox" value="'.$brass->id.'" data-initial="" >', false);

    config(['app.readererer_feature_flags' => []]);
    Feature::flushCache();

    expect($rehearsal->fresh()->appliesToEnsemble($brass))->toBeTrue();
    expect(TermDate::forEnsembles([$brass->id])->exists())->toBeTrue();
    $this->get(route('terms.edit', $term))->assertDontSee('rehearsal_ensemble_options');
});
