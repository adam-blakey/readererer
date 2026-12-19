<?php

use App\Enums\UserRole;
use App\Features\RegisterDepNotes;
use App\Models\Ensemble;
use App\Models\Term;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;

function register_page_for_dep_notes(): TestResponse
{
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date(Term::factory()->create());
    join_ensemble(make_user(UserRole::Member), $ensemble);

    return test()->actingAs(make_user(UserRole::Moderator))
        ->get(route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $termDate]))
        ->assertOk();
}

test('with the flag on the register tells "Fill from poll" to add dep names after existing notes', function () {
    config(['app.readererer_feature_flags' => [RegisterDepNotes::class => ['enabled' => true]]]);
    Feature::flushCache();

    register_page_for_dep_notes()->assertSee('data-append-poll-notes');
});

test('with the flag off the register only fills dep names into empty notes', function () {
    register_page_for_dep_notes()->assertDontSee('data-append-poll-notes');
});
