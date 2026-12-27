<?php

use App\Enums\UserRole;
use App\Features\ApproveClaimedDetails;
use App\Models\Ensemble;
use App\Models\User;
use App\Notifications\EmailLink;
use Illuminate\Support\Facades\Notification;
use Laravel\Pennant\Feature;

beforeEach(function () {
    $this->ensemble = Ensemble::factory()->create();
    $this->login = make_user(UserRole::Ensemble);
    join_ensemble_without_instrument($this->login, $this->ensemble);
});

function claimable_member(Ensemble $ensemble, array $attributes = []): User
{
    $member = make_user(UserRole::Member, $attributes);
    join_ensemble_without_instrument($member, $ensemble);

    return $member;
}

test('the ensemble login is invited to set up an account on the home page and dashboard', function () {
    $this->actingAs($this->login)->get('/')->assertSee(route('claim-account.index'));
    $this->actingAs($this->login)->get('/dashboard')->assertSee(route('claim-account.index'));
    $this->actingAs(make_user())->get('/')->assertDontSee(route('claim-account.index'));
});

test('the page lists the ensemble members with claim buttons or the reason they cannot be claimed, never their usernames', function () {
    $new = claimable_member($this->ensemble, ['first_name' => 'Newbie']);
    $set_up = claimable_member($this->ensemble, ['first_name' => 'Settled', 'username' => 'settled.user', 'last_login_at' => now()]);
    $outsider = make_user(UserRole::Member, ['first_name' => 'Outsider']);

    $this->actingAs($this->login)->get('/claim-account')
        ->assertOk()
        ->assertSee('Newbie')
        ->assertSee(route('claim-account.store', $new))
        ->assertDontSee($new->username)
        ->assertSee('Settled')
        ->assertSee('Already set up. Log in with your own details.')
        ->assertDontSee('settled.user')
        ->assertDontSee(route('claim-account.store', $set_up))
        ->assertDontSee('Outsider');

    $this->actingAs(make_user())->get('/claim-account')->assertForbidden();
});

test('the page searches names only, not usernames or email addresses', function () {
    claimable_member($this->ensemble, ['first_name' => 'Newbie', 'username' => 'hidden.handle', 'email' => 'hidden@example.com']);

    $this->actingAs($this->login)->get('/claim-account?search=Newbie')->assertSee('Newbie');
    $this->actingAs($this->login)->get('/claim-account?search=hidden')->assertDontSee('Newbie');
});

test('moderators and above with no email address cannot be claimed and the page says why', function () {
    Notification::fake();
    $member = make_user(UserRole::Member, ['first_name' => 'Plain', 'email' => null]);
    $moderator = make_user(UserRole::Moderator, ['first_name' => 'Chair', 'email' => null]);
    $admin = make_user(UserRole::Admin, ['first_name' => 'Boss', 'email' => 'boss@example.com']);
    foreach ([$member, $moderator, $admin] as $user) {
        join_ensemble_without_instrument($user, $this->ensemble);
    }

    $this->actingAs($this->login)->get('/claim-account')
        ->assertSee(route('claim-account.store', $member))
        ->assertDontSee(route('claim-account.store', $moderator))
        ->assertSee('No email address saved. Ask an admin to add one.')
        ->assertSee(route('claim-account.store', $admin));

    $this->actingAs($this->login)->post(route('claim-account.store', $moderator), ['email' => 'takeover@example.com'])->assertForbidden();
    expect($moderator->fresh()->email)->toBeNull();

    $this->actingAs($this->login)->post(route('claim-account.store', $admin))->assertSessionHas('status');
    Notification::assertSentTo($admin, EmailLink::class);
    Notification::assertNotSentTo($moderator, EmailLink::class);
});

test('claiming emails a login link and makes the member choose a password', function () {
    Notification::fake();
    $member = claimable_member($this->ensemble);

    $this->actingAs($this->login)->post(route('claim-account.store', $member))->assertRedirect()->assertSessionHas('status');

    Notification::assertSentTo($member, EmailLink::class);
    expect($member->fresh()->must_change_password)->toBeTrue();
});

test('members who have logged in or are in another ensemble cannot be claimed', function () {
    Notification::fake();

    foreach ([
        claimable_member($this->ensemble, ['last_login_at' => now()]),
        make_user(),
    ] as $member) {
        $this->actingAs($this->login)->post(route('claim-account.store', $member))->assertForbidden();
    }

    $this->actingAs(make_user(UserRole::Admin))->post(route('claim-account.store', claimable_member($this->ensemble)))->assertForbidden();
    Notification::assertNothingSent();
});

test('members with no email address claim by entering one', function () {
    Notification::fake();
    $member = claimable_member($this->ensemble, ['email' => null]);
    $other = claimable_member($this->ensemble, ['email' => 'stored@example.com']);
    $taken = make_user(UserRole::Member, ['email' => 'taken@example.com']);

    $this->actingAs($this->login)->get('/claim-account')->assertSee('name="email"', false);

    $this->actingAs($this->login)->post(route('claim-account.store', $member), ['email' => 'TAKEN@example.com'])->assertSessionHasErrors('email');
    $this->actingAs($this->login)->post(route('claim-account.store', $member))->assertSessionHasErrors('email');
    Notification::assertNothingSent();

    $this->actingAs($this->login)->post(route('claim-account.store', $member), ['email' => 'mine@example.com'])->assertSessionHas('status');
    expect($member->fresh())->email->toBe('mine@example.com')->details_locked->toBeTrue();
    Notification::assertSentTo($member, EmailLink::class);

    $this->actingAs($this->login)->get('/claim-account')
        ->assertSee(route('claim-account.store', $other))
        ->assertDontSee('name="email"', false)
        ->assertSee('We will email a login link to the address we already have.')
        ->assertDontSee('stored@example.com');
    $this->actingAs($this->login)->post(route('claim-account.store', $other), ['email' => 'hijack@example.com'])->assertSessionHas('status');
    expect($other->fresh())->email->toBe('stored@example.com')->details_locked->toBeFalse();
    Notification::assertSentTo($other, EmailLink::class);
});

function turn_on_claim_approval(): void
{
    config(['app.readererer_feature_flags.'.ApproveClaimedDetails::class => ['enabled' => true]]);
    Feature::flushCache();
}

function claimed_details(): array
{
    return ['phone_number' => '07700 900987', 'address_line1' => '1 Stored Street', 'emergency_contact_name' => 'Stored Contact', 'date_of_birth' => '1987-06-05', 'has_photo_permission' => true];
}

test('a member who claimed with a typed address can neither see nor change the personal details until an admin approves', function () {
    turn_on_claim_approval();
    $member = claimable_member($this->ensemble, ['email' => 'typed@example.com', 'details_locked' => true, 'first_name' => 'Ada', 'last_name' => 'Lovelace'] + claimed_details());
    $admin = make_user(UserRole::Admin);
    $payload = ['first_name' => 'Ada', 'last_name' => 'King', 'email' => 'typed@example.com'];

    foreach (['users.show', 'users.edit'] as $route) {
        $this->actingAs($member)->get(route($route, $member))->assertOk()
            ->assertSee('An admin needs to check that this account is yours')
            ->assertDontSee(['07700 900987', '1 Stored Street', 'Stored Contact', '1987', 'has_photo_permission', route('users.details.approve', $member)]);
    }
    $this->patch(route('users.update', $member), $payload + ['phone_number' => 'changed', 'date_of_birth' => '', 'has_photo_permission' => '0'])->assertSessionHasNoErrors();
    expect($member->refresh())->last_name->toBe('King')->phone_number->toBe('07700 900987')->has_photo_permission->toBeTrue()
        ->and($member->date_of_birth->format('Y-m-d'))->toBe('1987-06-05');
    $this->patch(route('users.details.approve', $member))->assertForbidden();
    $this->get(route('dashboard'))->assertDontSee('Check who claimed these accounts');

    $this->actingAs($admin)->get(route('dashboard'))->assertSee('Check who claimed these accounts')->assertSee('Ada King');
    $this->get(route('users.show', $member))->assertSee('Is typed@example.com really Ada King?')->assertSee('1 Stored Street');
    $this->patch(route('users.details.approve', $member))->assertRedirect()->assertSessionHas('status', 'Ada King can now see and change their personal details.');
    $this->get(route('dashboard'))->assertDontSee('Check who claimed these accounts');

    $this->actingAs($member->refresh())->get(route('users.show', $member))->assertSee('1 Stored Street')->assertDontSee('An admin needs to check');
    $this->patch(route('users.update', $member), $payload + ['phone_number' => 'changed']);
    expect($member->refresh()->phone_number)->toBe('changed');
});

test('only an admin other than the member can approve them, and only while they wait', function () {
    turn_on_claim_approval();
    $locked = claimable_member($this->ensemble, ['details_locked' => true]);
    $promoted = make_user(UserRole::Admin, ['details_locked' => true]);

    $this->actingAs(make_user(UserRole::Moderator))->patch(route('users.details.approve', $locked))->assertForbidden();
    $this->actingAs($promoted)->patch(route('users.details.approve', $promoted))->assertForbidden();
    $this->actingAs($promoted)->patch(route('users.details.approve', make_user()))->assertForbidden();
    expect($locked->refresh()->details_locked)->toBeTrue();

    $this->actingAs($promoted)->patch(route('users.details.approve', $locked))->assertRedirect();
    expect($locked->refresh()->details_locked)->toBeFalse();
});

test('with approval turned off, a claimed account shows its details straight away', function () {
    $member = claimable_member($this->ensemble, ['details_locked' => true] + claimed_details());

    $this->actingAs($member)->get(route('users.show', $member))->assertSee('1 Stored Street');
    $this->actingAs(make_user(UserRole::Admin))->get(route('dashboard'))->assertDontSee('Check who claimed these accounts');
});

test('logging in records the time', function () {
    $member = make_user(UserRole::Member, ['password' => 'secret-password']);

    $this->post('/login', ['username' => $member->username, 'password' => 'secret-password']);

    expect($member->fresh()->last_login_at)->not->toBeNull();
});
