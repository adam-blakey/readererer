<?php

use App\Enums\AttendanceStatus;
use App\Enums\RegisterStatus;
use App\Enums\UserRole;
use App\Features\MembershipDates;
use App\Mail\AttendanceListMail;
use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\RegisterEntry;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Models\UserEnsemble;
use App\Services\MembermojoImporter;
use Laravel\Pennant\Feature;

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
    config(['app.readererer_feature_flags.'.MembershipDates::class => ['enabled' => true]]);
    Feature::flushCache();
    $this->ensemble = Ensemble::factory()->create();
    $this->admin = make_user(UserRole::Admin);
    $this->user = make_user(UserRole::Member, ['first_name' => 'Clarinda', 'last_name' => 'Reed']);
    $this->period = fn (?string $starts_on, ?string $ends_on, ?User $user = null) => UserEnsemble::create([
        'user_id' => ($user ?? $this->user)->id,
        'ensemble_id' => $this->ensemble->id,
        'instrument_family_id' => make_instrument_family()->id,
        'starts_on' => $starts_on,
        'ends_on' => $ends_on,
    ]);
    $this->add = fn (?string $starts_on) => $this->actingAs($this->admin)->post(route('ensembles.members.store', $this->ensemble), [
        'user_id' => $this->user->id,
        'instrument_family_id' => make_instrument_family()->id,
        'starts_on' => $starts_on,
    ]);
});

function rehearsal_on(Term $term, string $day): TermDate
{
    return TermDate::factory()->create(['term_id' => $term, 'start_datetime' => "$day 19:00", 'end_datetime' => "$day 21:00"]);
}

test('adding a member from either page or with a new account records the start date', function () {
    ($this->add)('2026-09-01')->assertSessionHasNoErrors();
    expect($this->user->memberships()->sole()->starts_on->toDateString())->toBe('2026-09-01');

    $other = make_user();
    $this->post(route('users.ensembles.store', $other), [
        'ensemble_id' => $this->ensemble->id,
        'instrument_family_id' => make_instrument_family()->id,
        'starts_on' => '2026-06-15',
    ])->assertSessionHasNoErrors();
    expect($other->memberships()->sole()->starts_on->toDateString())->toBe('2026-06-15');

    $this->get(route('users.create'))->assertSee('value="2026-06-15"', false);
    $this->post(route('users.store'), [
        'first_name' => 'Oboline', 'last_name' => 'Pipe', 'role' => UserRole::Member->value,
        'ensemble' => $this->ensemble->id, 'instrument_family' => make_instrument_family()->id, 'starts_on' => '2026-07-01',
    ])->assertSessionHasNoErrors();
    expect(User::firstWhere('first_name', 'Oboline')->memberships()->sole()->starts_on->toDateString())->toBe('2026-07-01');
});

test('a returning member cannot start before they last left', function (?string $starts_on, bool $allowed) {
    ($this->period)('2020-01-01', '2026-03-31');

    $response = ($this->add)($starts_on);

    $allowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('starts_on');
    expect($this->user->memberships()->count())->toBe($allowed ? 2 : 1);
})->with([
    'no date' => [null, false],
    'their last day' => ['2026-03-31', false],
    'the day after' => ['2026-04-01', true],
]);

test('a membership is ended with a date and can be corrected', function () {
    $membership = ($this->period)('2020-01-01', null);

    $this->actingAs($this->admin)->get(route('memberships.edit', [$membership, 'end' => 1]))
        ->assertOk()->assertSee('value="2026-06-15"', false)->assertDontSee('data-dirty-check', false);
    $this->get(route('memberships.edit', $membership))->assertSee('data-dirty-check', false);
    $this->patch(route('memberships.update', $membership), ['starts_on' => '2020-01-01', 'ends_on' => '2019-12-31'])
        ->assertSessionHasErrors('ends_on');
    $this->patch(route('memberships.update', $membership), ['starts_on' => null, 'ends_on' => '2026-06-14'])
        ->assertSessionHasNoErrors()->assertRedirect(route('users.show', $this->user));

    expect($membership->fresh()->ends_on->toDateString())->toBe('2026-06-14')
        ->and($this->user->fresh()->can('view', $this->ensemble))->toBeFalse();

    $current = ($this->period)('2026-06-15', null);
    $this->patch(route('memberships.update', $membership), ['starts_on' => null, 'ends_on' => null])->assertSessionHasErrors('starts_on');
    $this->patch(route('memberships.update', $current), ['starts_on' => '2026-06-14', 'ends_on' => null])->assertSessionHasErrors('starts_on');

    $this->delete(route('memberships.destroy', $membership));
    expect($this->user->memberships()->pluck('id')->all())->toBe([$current->id]);
});

test('nobody has a current and an upcoming membership of one ensemble', function () {
    ($this->period)('2026-01-01', '2026-07-31');
    $past = ($this->period)('2020-01-01', '2020-12-31');

    $this->actingAs($this->admin)
        ->patch(route('memberships.update', $past), ['starts_on' => '2026-09-01', 'ends_on' => null])
        ->assertSessionHasErrors('starts_on');
});

test('only those who can manage the member or the ensemble can change a membership', function () {
    $membership = ($this->period)(null, null);
    $admins = ($this->period)(null, null, make_user(UserRole::Admin));
    $shared = $this->ensemble->createSharedLogin()->memberships()->sole();

    $this->actingAs($this->user)->get(route('memberships.edit', $membership))->assertForbidden();
    $this->actingAs(make_user(UserRole::Moderator))->get(route('memberships.edit', $membership))->assertOk();
    $this->get(route('memberships.edit', $admins))->assertForbidden();
    $this->delete(route('memberships.destroy', $admins))->assertForbidden();
    $this->actingAs($this->admin)->delete(route('memberships.destroy', $shared))->assertNotFound();
});

test('the members page separates current, future and former members', function () {
    ($this->period)('2026-01-01', null);
    ($this->period)('2020-01-01', '2020-12-31');
    ($this->period)('2026-09-01', null, make_user(attributes: ['first_name' => 'Futura', 'last_name' => 'Horn']));
    $archived = make_user(attributes: ['first_name' => 'Archie', 'last_name' => 'Vist']);
    ($this->period)(null, '2024-12-31', $archived);
    $archived->delete();

    $this->actingAs($this->admin)->get(route('ensembles.members.index', $this->ensemble))->assertOk()->assertSeeInOrder([
        'Members (1)', 'Clarinda Reed', '1 January 2026 – present',
        'Future members (1)', 'Futura Horn', 'From 1 September 2026', 'Edit dates',
        'Former members (2)', 'Archie Vist', 'Start not recorded – 31 December 2024', 'Clarinda Reed', '1 January 2020 – 31 December 2020',
    ]);

    $this->actingAs($this->user)->get(route('ensembles.members.index', $this->ensemble))
        ->assertOk()->assertSee('Futura Horn')->assertDontSee('Former members');
});

test('the poll shows a returning member once and takes no replies for dates they are not a member', function () {
    ($this->period)('2026-01-01', '2026-06-20');
    ($this->period)('2026-07-10', null)->update(['instrument_family_id' => make_instrument_family('Harp')->id]);
    $term = Term::factory()->create();
    [$before, $between, $after] = array_map(fn ($day) => rehearsal_on($term, $day), ['2026-06-20', '2026-07-01', '2026-07-10']);
    $poll = [$this->ensemble, $term];

    $response = $this->actingAs($this->admin)->get(route('attendance.poll.show', $poll))->assertOk()->assertSee('Not a member on this date')->assertSee('Harp');
    expect($response->viewData('members'))->toHaveCount(1)
        ->and($response->viewData('dates_outside_membership'))->toBe([$this->user->id => [$between->id]]);
    $this->get(route('attendance.poll.show', [...$poll, 'member' => $this->user->id]))->assertOk()->assertSee('Not a member on this date');

    $this->post(route('attendance.poll.store', $poll), collect([$before, $between, $after])
        ->mapWithKeys(fn ($date) => ["status-t{$date->id}m{$this->user->id}" => AttendanceStatus::Attending->value])->all());
    expect(Attendance::pluck('term_date_id')->all())->toBe([$before->id, $after->id]);
});

test('a date\'s pages and email list who was a member that day', function () {
    ($this->period)('2020-01-01', '2026-05-31');
    ($this->period)('2026-06-01', null, make_user(attributes: ['first_name' => 'Newt', 'last_name' => 'Joiner']));
    $date = rehearsal_on(Term::factory()->create(), '2026-05-31');

    $this->actingAs($this->admin)->get(route('term-dates.show', $date))->assertSee('Clarinda Reed')->assertDontSee('Newt Joiner');
    $this->get(route('attendance.register.show', [$this->ensemble, $date]))->assertSee('Clarinda Reed')->assertDontSee('Newt Joiner');
    $this->post(route('attendance.register.store', [$this->ensemble, $date]), ['status' => [$this->user->id => RegisterStatus::Present->value]]);
    expect(RegisterEntry::sole()->user_id)->toBe($this->user->id);

    (new AttendanceListMail($date, $this->ensemble))->assertSeeInHtml('Clarinda')->assertDontSeeInHtml('Newt');
    expect($this->ensemble->membersOn($date)->pluck('users.id')->all())->toBe([$this->user->id]);
});

test('a future member\'s dashboard and calendar start with their membership', function () {
    ($this->period)('2026-07-01', null);
    rehearsal_on(Term::factory()->create(['name' => 'Summer']), '2026-06-22');
    $first = rehearsal_on(Term::factory()->create(['name' => 'Autumn']), '2026-07-02');

    $feed = $this->get(calendar_feed_url($this->user))->assertOk()->getContent();
    expect($feed)->toContain("term-date-{$first->id}-")->and(substr_count($feed, 'BEGIN:VEVENT'))->toBe(1);

    $response = $this->actingAs($this->user)->get(route('dashboard'))->assertOk();
    expect($response->viewData('nextRehearsal')->id)->toBe($first->id);
});

test('with the flag off members are removed and added without dates', function () {
    config(['app.readererer_feature_flags.'.MembershipDates::class => ['enabled' => false]]);
    Feature::flushCache();
    $membership = ($this->period)(null, null);

    $this->actingAs($this->admin)->get(route('ensembles.members.index', $this->ensemble))
        ->assertSee('Remove')->assertDontSee('End membership')->assertDontSee('Start date');
    $this->get(route('memberships.edit', $membership))->assertBadRequest();

    $membership->update(['ends_on' => '2026-03-31']);
    ($this->add)('2030-01-01')->assertSessionHasNoErrors();
    expect($this->user->ensembles()->sole()->pivot->starts_on->toDateString())->toBe('2026-04-01');
});

test('archiving a user ends the memberships under way, and unarchiving the same day reopens them', function () {
    $current = ($this->period)('2020-01-01', null);
    $other = Ensemble::factory()->create();
    $upcoming = UserEnsemble::create(['user_id' => $this->user->id, 'ensemble_id' => $other->id, 'starts_on' => '2026-09-01']);

    $this->actingAs($this->admin)->get(route('users.index'))->assertSeeInOrder([
        'Archive Clarinda Reed', 'Today becomes the last day of their membership of:', $this->ensemble->name, '1 January 2020 – present',
    ]);
    $this->delete(route('users.destroy', $this->user));

    expect($this->user->fresh()->trashed())->toBeTrue()
        ->and($current->fresh()->ends_on->toDateString())->toBe('2026-06-15')
        ->and($upcoming->fresh()->ends_on)->toBeNull();

    $this->patch(route('users.restore', $this->user));

    expect($this->user->fresh()->trashed())->toBeFalse()
        ->and($current->fresh()->ends_on)->toBeNull()
        ->and($this->user->memberships()->count())->toBe(2);
});

test('unarchiving on a later day starts a new membership and keeps the old one', function () {
    $left = ($this->period)('2015-01-01', '2016-12-31');
    $current = ($this->period)('2020-01-01', null);
    $this->actingAs($this->admin)->delete(route('users.destroy', $this->user));

    $this->travelTo('2026-12-01 12:00:00');
    $this->patch(route('users.restore', $this->user));

    $membership = $this->user->ensembles()->sole()->pivot;
    expect($membership->starts_on->toDateString())->toBe('2026-12-01')
        ->and($membership->instrument_family_id)->toBe($current->instrument_family_id)
        ->and($current->fresh()->ends_on->toDateString())->toBe('2026-06-15')
        ->and($left->fresh()->ends_on->toDateString())->toBe('2016-12-31')
        ->and($this->user->memberships()->count())->toBe(3);
});

test('with the flag off archiving leaves memberships alone', function () {
    config(['app.readererer_feature_flags.'.MembershipDates::class => ['enabled' => false]]);
    Feature::flushCache();
    $membership = ($this->period)(null, null);

    $this->actingAs($this->admin)->get(route('users.index'))->assertDontSee('Today becomes the last day');
    $this->delete(route('users.destroy', $this->user));
    $this->patch(route('users.restore', $this->user));

    expect($this->user->memberships()->sole()->only(['id', 'starts_on', 'ends_on']))->toBe(['id' => $membership->id, 'starts_on' => null, 'ends_on' => null]);
});

test('archiving Membermojo leavers ends their memberships', function () {
    $membership = ($this->period)('2020-01-01', null);
    $this->user->forceFill(['membermojo_id' => 7])->save();

    (new MembermojoImporter([], archiveLeavers: true))->import();

    expect($this->user->fresh()->trashed())->toBeTrue()
        ->and($membership->fresh()->ends_on->toDateString())->toBe('2026-06-15');
});

test('the user page shows every membership, newest first', function () {
    ($this->period)('2020-01-01', '2022-12-31');
    ($this->period)('2026-01-01', null);

    $this->actingAs($this->user)->get(route('users.show', $this->user))
        ->assertOk()->assertSeeInOrder(['Membership history', '1 January 2026 – present', '1 January 2020 – 31 December 2022'])->assertDontSee('Edit dates');
    $this->actingAs($this->admin)->get(route('users.show', $this->user))->assertSee('Edit dates');
});

test('the migration ends the memberships of users who are already archived', function () {
    $archived = ($this->period)(null, null);
    $active = ($this->period)(null, null, make_user());
    $this->user->forceFill(['deleted_at' => '2025-03-04 23:30:00'])->save();

    (require database_path('migrations/2026_12_26_200000_end_memberships_of_archived_users.php'))->up();

    expect($archived->fresh()->ends_on->toDateString())->toBe('2025-03-04')->and($active->fresh()->ends_on)->toBeNull();
});
