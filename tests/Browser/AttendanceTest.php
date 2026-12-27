<?php

use App\Enums\AttendanceStatus;
use App\Enums\RegisterStatus;
use App\Enums\UserRole;
use App\Features\RegisterDepNotes;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\RegisterEntry;
use App\Models\Term;

test('an admin can mark a member as attending on the poll and save it', function () {
    config(['app.readererer_assume_attending' => false]);

    $ensemble = Ensemble::factory()->create();
    $term = Term::factory()->create();
    $termDate = make_term_date($term);

    $member = make_user(UserRole::Member, ['first_name' => 'Jo', 'last_name' => 'Bloggs']);
    join_ensemble($member, $ensemble);

    $this->actingAs(make_user(UserRole::Admin));

    $pollPath = route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term], absolute: false);

    visit($pollPath)
        ->assertSee('Jo Bloggs')
        ->assertButtonDisabled('Save')
        ->click('.three-state-checkbox')
        ->assertPresent('.three-state-checkbox-attending')
        ->assertButtonEnabled('Save')
        ->press('Save')
        ->assertPathIs($pollPath)
        ->assertPresent('.three-state-checkbox-attending')
        ->assertNoJavaScriptErrors();

    $attendance = Attendance::sole();
    expect($attendance->user_id)->toBe($member->id)
        ->and($attendance->term_date_id)->toBe($termDate->id)
        ->and($attendance->status)->toBe(AttendanceStatus::Attending);
});

test('saving the poll sends dep names only for the cells that changed', function () {
    config(['app.readererer_assume_attending' => false, 'app.readererer_depping' => true]);

    $ensemble = Ensemble::factory()->create();
    $term = Term::factory()->create();
    $termDate = make_term_date($term);

    [$member] = collect(range(1, 3))->map(fn () => tap(make_user(UserRole::Member), fn ($member) => join_ensemble($member, $ensemble)));
    $cell = "t{$termDate->id}m{$member->id}";

    $this->actingAs(make_user(UserRole::Admin));

    $page = visit(route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term], absolute: false))
        ->assertButtonDisabled('Save')
        ->click("[data-input-id=status-$cell]")
        ->click("[data-input-id=status-$cell]")
        ->click("[data-input-id=status-$cell]")
        ->type("#dep-$cell", 'Jane Dep')
        ->assertButtonEnabled('Save');

    $page->assertScript("(() => {
        const form = document.querySelector('form[data-dirty-check]');
        form.addEventListener('submit', (event) => event.preventDefault(), { once: true });
        form.requestSubmit();

        return [...new FormData(form).keys()].filter((name) => name.startsWith('dep-')).join();
    })()", "dep-$cell");

    // The bubble also shows on hover, and on the last row it can cover the save button.
    $page->keys("#dep-$cell", 'Escape')
        ->hover('.navbar-brand')
        ->press('Save')
        ->assertSee('Replies saved.');

    expect(Attendance::sole())
        ->user_id->toBe($member->id)
        ->status->toBe(AttendanceStatus::Depping)
        ->dep_name->toBe('Jane Dep');
});

test('a moderator can mark everyone present on the register and save it', function () {
    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date();

    foreach (range(1, 2) as $i) {
        join_ensemble(make_user(UserRole::Member), $ensemble);
    }

    $this->actingAs(make_user(UserRole::Moderator));

    visit(route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $termDate], absolute: false))
        ->assertSee('This register has not been taken yet.')
        ->assertButtonDisabled('Save register')
        ->click('All present')
        ->press('Save register')
        ->assertSee('Register saved.')
        ->assertSee('Present: 2')
        ->assertNoJavaScriptErrors();

    expect(RegisterEntry::where('status', RegisterStatus::Present)->count())->toBe(2);
});

test('filling the register from the poll adds a dep to an existing note only with the flag on', function (bool $flag, string $expected) {
    config([
        'app.readererer_depping' => true,
        'app.readererer_feature_flags.'.RegisterDepNotes::class => ['enabled' => $flag],
    ]);

    $ensemble = Ensemble::factory()->create();
    $termDate = make_term_date();
    $member = make_user(UserRole::Member);
    join_ensemble($member, $ensemble);
    $moderator = make_user(UserRole::Moderator);

    Attendance::create([
        'user_id' => $member->id,
        'term_date_id' => $termDate->id,
        'ensemble_id' => $ensemble->id,
        'status' => AttendanceStatus::Depping,
        'dep_name' => 'Jo Bloggs',
        'edit_user_id' => $moderator->id,
        'edit_ip' => '127.0.0.1',
    ]);
    RegisterEntry::create([
        'user_id' => $member->id,
        'term_date_id' => $termDate->id,
        'ensemble_id' => $ensemble->id,
        'status' => RegisterStatus::Unmarked,
        'notes' => 'Late train',
    ]);

    $this->actingAs($moderator);

    visit(route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $termDate], absolute: false))
        ->click('Fill from poll')
        ->assertValue('input[name="notes['.$member->id.']"]', $expected)
        ->assertNoJavaScriptErrors();
})->with([
    'flag on' => [true, 'Late train; Dep: Jo Bloggs'],
    'flag off' => [false, 'Late train'],
]);
