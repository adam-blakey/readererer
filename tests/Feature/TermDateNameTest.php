<?php

use App\Enums\UserRole;
use App\Models\Term;

function save_term_date_name(Term $term, int $dateId, string $name): void
{
    test()->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $term), [
        'name' => $term->name,
        'slug' => $term->slug,
        'term_dates' => [[
            'id' => $dateId,
            'name' => $name,
            'start_datetime' => '2026-12-12 19:30:00',
            'end_datetime' => '2026-12-12 21:30:00',
        ]],
    ])->assertSessionHasNoErrors();
}

test('the term form saves a name and the date\'s page shows it with the date and time', function () {
    $date = make_term_date($term = Term::factory()->create());

    $this->actingAs(make_user(UserRole::Admin))->get(route('terms.edit', $term))->assertSee('term_dates[0][name]', false);
    save_term_date_name($term, $date->id, 'Christmas concert');

    expect($date->fresh()->name)->toBe('Christmas concert');
    $this->actingAs(make_user(UserRole::Admin))->get(route('term-dates.show', $date))
        ->assertSeeInOrder(['Christmas concert', 'Sat, 12 Dec 2026, 19:30–21:30']);
});
