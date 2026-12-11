<?php

use App\Enums\UserRole;
use App\Features\ConcertDayRehearsals;
use App\Models\Term;
use App\Models\TermDate;
use Laravel\Pennant\Feature;

function save_concert_day_times(Term $term, int $dateId, array $times)
{
    return test()->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [[
            'id' => $dateId,
            'start_datetime' => '2026-12-12 19:30:00',
            'end_datetime' => '2026-12-12 21:30:00',
            ...$times,
        ]],
    ]);
}

test('with the flag on, the term form saves arrival and rehearsal times and the date\'s page shows them', function () {
    config(['app.readererer_feature_flags' => [ConcertDayRehearsals::class => ['enabled' => true]], 'app.readererer_twenty_four_hour_clock' => false]);
    Feature::flushCache();
    $date = make_term_date($term = Term::factory()->create());

    $this->actingAs(make_user(UserRole::Admin))->get(route('terms.edit', $term))->assertSee('term_dates[0][rehearsal_start_time]', false);
    save_concert_day_times($term, $date->id, ['arrival_time' => '1:30pm', 'rehearsal_start_time' => '2:00pm', 'rehearsal_end_time' => '4:30pm'])->assertSessionHasNoErrors();

    expect($date->fresh()->only(...TermDate::DAY_TIMES))->toBe(['arrival_time' => '13:30', 'rehearsal_start_time' => '14:00', 'rehearsal_end_time' => '16:30']);
    $this->actingAs(make_user(UserRole::Admin))->get(route('term-dates.show', $date))
        ->assertSeeInOrder([__('Arrival'), '1:30pm', __('Rehearsal'), '2:00pm–4:30pm']);
});

test('a rehearsal must start before it ends, and needs a start when it has an end', function () {
    config(['app.readererer_feature_flags' => [ConcertDayRehearsals::class => ['enabled' => true]]]);
    Feature::flushCache();
    $date = make_term_date($term = Term::factory()->create());

    save_concert_day_times($term, $date->id, ['rehearsal_start_time' => '16:00', 'rehearsal_end_time' => '14:00'])->assertSessionHasErrors('term_dates.0.rehearsal_end_time');
    save_concert_day_times($term, $date->id, ['rehearsal_end_time' => '14:00'])->assertSessionHasErrors('term_dates.0.rehearsal_start_time');
});

test('with the flag off, the form has no rehearsal fields and keeps stored times', function () {
    $date = make_term_date($term = Term::factory()->create());
    $date->update(['rehearsal_start_time' => '14:00']);

    $this->actingAs(make_user(UserRole::Admin))->get(route('terms.edit', $term))->assertDontSee('term_dates[0][rehearsal_start_time]', false);
    save_concert_day_times($term, $date->id, [])->assertSessionHasNoErrors();

    expect($date->fresh()->rehearsal_start_time)->toBe('14:00');
    $this->actingAs(make_user(UserRole::Admin))->get(route('term-dates.show', $date))->assertDontSee('14:00–');
});
