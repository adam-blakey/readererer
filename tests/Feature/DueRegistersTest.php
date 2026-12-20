<?php

use App\Enums\UserRole;
use App\Features\DueRegisters;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\TermDate;
use Laravel\Pennant\Feature;

function due_register_date(string $start, string $end, ?Ensemble $concertFor = null): TermDate
{
    $termDate = TermDate::forceCreate([
        'term_id' => Term::factory()->create()->id,
        'start_datetime' => now()->modify($start),
        'end_datetime' => now()->modify($end),
    ]);

    if ($concertFor) {
        $termDate->concert_ensembles()->attach($concertFor);
    }

    return $termDate;
}

function turn_on_due_registers(): void
{
    config(['app.readererer_feature_flags' => [DueRegisters::class => ['enabled' => true]]]);
    Feature::flushCache();
}

test('with the flag on the register page lists every due date with a link for each ensemble that meets', function () {
    turn_on_due_registers();
    $this->travelTo(today()->setTime(18, 0));
    config(['app.readererer_reminder_minutes' => 120]);
    [$wind, $brass] = Ensemble::factory()->count(2)->create()->all();

    $rehearsal = due_register_date('-1 hour', '+1 hour');
    $concert = due_register_date('-30 minutes', '+2 hours', $brass);
    due_register_date('+1 day', '+1 day +2 hours');

    $moderator = make_user(UserRole::Moderator);
    $response = $this->actingAs($moderator)->get(route('attendance.register.index'))
        ->assertOk()
        ->assertSee('Due now')
        ->assertSee(route('attendance.register.show', ['ensemble' => $wind, 'termDate' => $rehearsal]))
        ->assertSee(route('attendance.register.show', ['ensemble' => $brass, 'termDate' => $rehearsal]))
        ->assertSee(route('attendance.register.show', ['ensemble' => $brass, 'termDate' => $concert]));

    $due = $response->viewData('registers_due');

    expect($due->pluck('term_date.id')->all())->toBe([$rehearsal->id, $concert->id])
        ->and($due->last()['ensembles']->pluck('id')->all())->toBe([$brass->id])
        ->and($this->actingAs($moderator)->get('/dashboard')->viewData('registersDue')->pluck('term_date.id')->all())
        ->toBe([$rehearsal->id, $concert->id]);
});

test('with the flag off the register page has no due now section', function () {
    $this->travelTo(today()->setTime(18, 0));
    Ensemble::factory()->create();
    due_register_date('-1 hour', '+1 hour');

    $this->actingAs(make_user(UserRole::Moderator))->get(route('attendance.register.index'))
        ->assertOk()
        ->assertDontSee('Due now');
});

test('the due now section is left off the past tab and when nothing is due', function () {
    turn_on_due_registers();
    $this->travelTo(today()->setTime(18, 0));
    Ensemble::factory()->create();
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)->get(route('attendance.register.index'))->assertDontSee('Due now');

    due_register_date('-1 hour', '+1 hour');

    $this->actingAs($moderator)->get(route('attendance.register.index', ['past' => 1]))->assertDontSee('Due now');
});

test('dates of an archived term are not due', function () {
    $this->travelTo(today()->setTime(18, 0));
    Ensemble::factory()->create();
    due_register_date('-1 hour', '+1 hour')->term->delete();

    expect(TermDate::registersDueFor(make_user(UserRole::Moderator)))->toBeEmpty();
});
