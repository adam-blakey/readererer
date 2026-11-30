<?php

use App\Enums\AttendanceStatus;
use App\Enums\UserRole;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\Term;

beforeEach(function () {
    $this->ensemble = Ensemble::factory()->create();
    $this->term = Term::factory()->create();
    $this->termDate = make_term_date($this->term);
    $this->guest = make_user(UserRole::Guest);
    join_ensemble($this->guest, $this->ensemble);
    $this->other = make_user(UserRole::Member);
    join_ensemble($this->other, $this->ensemble);
    $this->url = route('attendance.poll.show', ['ensemble' => $this->ensemble->slug, 'term' => $this->term->slug]);
    $this->storeUrl = route('attendance.poll.store', ['ensemble' => $this->ensemble->slug, 'term' => $this->term->slug]);
});

test('a guest sees only their own replies', function () {
    $response = $this->actingAs($this->guest)->get($this->url)
        ->assertOk()
        ->assertSee("status-t{$this->termDate->id}m{$this->guest->id}", false)
        ->assertDontSee("status-t{$this->termDate->id}m{$this->other->id}", false)
        ->assertDontSee($this->other->name)
        ->assertDontSee(__('Only show me'));

    expect($response->viewData('members')->pluck('id')->all())->toBe([$this->guest->id]);
});

test('a guest can change only their own replies', function () {
    $this->actingAs($this->guest)->post($this->storeUrl, [
        "status-t{$this->termDate->id}m{$this->guest->id}" => AttendanceStatus::Attending->value,
        "status-t{$this->termDate->id}m{$this->other->id}" => AttendanceStatus::NotAttending->value,
    ])->assertRedirect();

    expect(Attendance::pluck('user_id')->all())->toBe([$this->guest->id]);
});

test('guests still cannot open polls of ensembles they do not play in', function (bool $joins) {
    $guest = make_user(UserRole::Guest);
    if ($joins) {
        join_ensemble_without_instrument($guest, $this->ensemble);
    }

    $this->actingAs($guest)->get($this->url)->assertForbidden();
    $this->actingAs($guest)
        ->post($this->storeUrl, ["status-t{$this->termDate->id}m{$guest->id}" => AttendanceStatus::Attending->value])
        ->assertForbidden();
})->with([
    'not in the ensemble' => [false],
    'in the ensemble without an instrument' => [true],
]);

test('guests still cannot see poll history', function () {
    $this->actingAs($this->guest)
        ->get(route('attendance.poll.history', ['ensemble' => $this->ensemble->slug, 'term' => $this->term->slug, 'user' => $this->guest]))
        ->assertForbidden();
});

test('members still see everyone', function () {
    $this->actingAs($this->other)->get($this->url)
        ->assertOk()
        ->assertSee("status-t{$this->termDate->id}m{$this->guest->id}", false);
});
