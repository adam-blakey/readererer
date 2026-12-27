<?php

use App\Enums\AttendanceStatus;
use App\Enums\EmailStatus;
use App\Enums\RegisterStatus;
use App\Enums\UserRole;
use App\Models\Attendance;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\RegisterEntry;
use App\Models\SetupGroup;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Mail::fake();
    Storage::fake('public');
    config(['session.driver' => 'database']);
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function erase(User $admin, User $user, ?string $name = null): TestResponse
{
    return test()->actingAs($admin)->delete(route('users.erase', $user), ['confirm_name' => $name ?? $user->name]);
}

test('erasing a user scrubs their personal data but keeps their attendance and register rows', function () {
    $admin = make_user(UserRole::Admin);
    $ensemble = Ensemble::factory()->create();
    $setupGroup = SetupGroup::factory()->create();
    $image = UploadedFile::fake()->image('face.png')->store('images/users', 'public');
    $user = make_user(UserRole::Member, ['image' => $image, 'setup_groups' => [$setupGroup->id], 'must_change_password' => true, 'address_line2' => 'Flat 2', 'address_city' => 'Testville', 'membermojo_id' => 'mm-1', 'member_since' => '2020-01-01', 'last_login_at' => now(), 'two_factor_secret' => 'SECRET', 'two_factor_recovery_codes' => ['code-1'], 'two_factor_last_timestep' => 123]);
    $email = $user->email;
    $passwordHash = $user->password;
    calendar_feed_url($user);

    join_ensemble($user, $ensemble, make_instrument_family());
    $ensemble->admins()->attach($user->id);
    $setupGroup->van_drivers()->attach($user->id, ['sort' => 1]);
    $termDate = make_term_date();
    DB::table('term_dates')->where('id', $termDate->id)->update(['van_driver_id' => $user->id]);

    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $user->id, 'ip_address' => '1.2.3.4', 'payload' => '', 'last_activity' => time()]);
    DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'x']);

    $attendance = Attendance::create(['user_id' => $user->id, 'edit_user_id' => $user->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => AttendanceStatus::Depping, 'dep_name' => 'Dep One', 'edit_ip' => '1.2.3.4']);
    $edited = Attendance::create(['user_id' => $admin->id, 'edit_user_id' => $user->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => AttendanceStatus::Depping, 'dep_name' => 'Dep Two', 'edit_ip' => '5.6.7.8']);
    $others = Attendance::create(['user_id' => $admin->id, 'edit_user_id' => $admin->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => AttendanceStatus::Depping, 'dep_name' => 'Dep Three', 'edit_ip' => '9.9.9.9']);
    $entry = RegisterEntry::create(['user_id' => $user->id, 'term_date_id' => $termDate->id, 'ensemble_id' => $ensemble->id, 'status' => RegisterStatus::Present, 'notes' => 'Broke a leg']);

    $log = EmailLog::create(['mailable_class' => 'X', 'status' => EmailStatus::Failed]);
    $recipient = $log->recipients()->create(['user_id' => $user->id, 'name' => $user->name, 'email' => $email, 'status' => EmailStatus::Failed, 'error_message' => "Rejected $email"]);

    erase($admin, $user)
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.index'))
        ->assertSessionHas('status');

    $user = User::withTrashed()->find($user->id);
    expect($user->trashed())->toBeTrue()
        ->and($user->name)->toBe("Former member #$user->id")
        ->and($user->email)->toBeNull()
        ->and($user->username)->toBe("erased-$user->id")
        ->and($user->password)->not->toBe($passwordHash)
        ->and(Hash::check('password', $user->password))->toBeFalse()
        ->and($user->remember_token)->toBeNull()
        ->and($user->calendar_token)->toBeNull()
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->must_change_password)->toBeFalse()
        ->and($user->image)->toBeNull()
        ->and($user->setup_groups()->exists())->toBeFalse()
        ->and($user->phone_number)->toBeNull()
        ->and($user->address_line1)->toBeNull()
        ->and($user->address_post_code)->toBeNull()
        ->and($user->emergency_contact_name)->toBeNull()
        ->and($user->emergency_contact_number)->toBeNull()
        ->and($user->date_of_birth)->toBeNull()
        ->and($user->address_line2)->toBeNull()
        ->and($user->address_city)->toBeNull()
        ->and($user->membermojo_id)->toBeNull()
        ->and($user->member_since)->toBeNull()
        ->and($user->last_login_at)->toBeNull()
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_last_timestep)->toBeNull();

    Storage::disk('public')->assertMissing($image);

    expect($user->ensembles()->count())->toBe(0)
        ->and($ensemble->admins()->count())->toBe(0)
        ->and($setupGroup->van_drivers()->count())->toBe(0)
        ->and($termDate->fresh()->van_driver_id)->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $email)->exists())->toBeFalse()
        ->and($attendance->fresh()->edit_ip)->toBe('')
        ->and($edited->fresh()->edit_ip)->toBe('')
        ->and($attendance->fresh()->dep_name)->toBeNull()
        ->and($edited->fresh()->dep_name)->toBeNull()
        ->and($others->fresh()->dep_name)->toBe('Dep Three')
        ->and($entry->fresh()->notes)->toBeNull()
        ->and($recipient->fresh()->only(['name', 'email', 'error_message']))->toBe(['name' => null, 'email' => null, 'error_message' => null]);

    $user->load('attendances');
    expect(member_status_totals([$user], $termDate, $ensemble)['attending'])->toBe(1)
        ->and(register_status_totals(RegisterEntry::where('term_date_id', $termDate->id)->get(), 1)['present'])->toBe(1);
});

test('a wrong confirmation name is rejected', function () {
    $user = make_user(UserRole::Member);

    erase(make_user(UserRole::Admin), $user, 'Someone Else')->assertSessionHasErrors('confirm_name');

    expect($user->fresh()->trashed())->toBeFalse()
        ->and($user->fresh()->email)->not->toBeNull();
});

test('a user with no last name can be erased by typing their first name', function () {
    $user = make_user(UserRole::Member);
    $user->update(['first_name' => 'adam.blakey123', 'last_name' => '']);

    erase(make_user(UserRole::Admin), $user, 'adam.blakey123')->assertSessionHasNoErrors();

    expect($user->fresh()->trashed())->toBeTrue();
});

test('only admins can erase, and not themselves', function () {
    $user = make_user(UserRole::Member);
    $admin = make_user(UserRole::Admin);

    erase(make_user(UserRole::Moderator), $user)->assertForbidden();
    erase($admin, $admin)->assertForbidden();

    $this->actingAs(make_user(UserRole::Moderator))->get(route('users.show', $user))->assertDontSee(__('Erase personal data'));
    $this->actingAs($admin)->get(route('users.show', $user))->assertSee(__('Erase personal data'));
});

test('a soft-deleted user can be shown and erased', function () {
    $admin = make_user(UserRole::Admin);
    $user = make_user(UserRole::Member);
    $user->delete();

    $this->actingAs($admin)->get(route('users.index', ['with_trashed' => 1]))
        ->assertSee(route('users.show', [$user, 'with_trashed' => 1]), false);

    $this->actingAs($admin)->get(route('users.show', [$user, 'with_trashed' => 1]))
        ->assertOk()
        ->assertSee(__('Erase personal data'))
        ->assertSee(route('users.restore', $user), false)
        ->assertDontSee(route('users.edit', $user), false)
        ->assertDontSee(__('Reset password'));

    erase($admin, $user)->assertRedirect(route('users.index'));

    expect(User::withTrashed()->find($user->id)->email)->toBeNull();
});

test('erasing deletes email snapshots naming the user, and a failing snapshot scan does not fail the request', function () {
    Storage::fake('local');
    $admin = make_user(UserRole::Admin);
    $user = make_user(UserRole::Member);
    $log = EmailLog::create(['mailable_class' => 'X', 'status' => EmailStatus::Sent]);
    $own = $log->recipients()->create(['user_id' => $user->id, 'status' => EmailStatus::Sent, 'view_uuid' => 'own-uuid']);
    $other = $log->recipients()->create(['user_id' => $admin->id, 'status' => EmailStatus::Sent, 'view_uuid' => 'other-uuid']);
    $unrelated = $log->recipients()->create(['user_id' => $admin->id, 'status' => EmailStatus::Sent, 'view_uuid' => 'unrelated-uuid']);
    Storage::disk('local')->put('emails/own-uuid.html', 'x');
    Storage::disk('local')->put('emails/other-uuid.html', 'List: '.$user->name);
    Storage::disk('local')->put('emails/unrelated-uuid.html', 'Nothing');

    erase($admin, $user)->assertSessionHas('status', __('Personal data erased.'));

    Storage::disk('local')->assertMissing('emails/own-uuid.html');
    Storage::disk('local')->assertMissing('emails/other-uuid.html');
    Storage::disk('local')->assertExists('emails/unrelated-uuid.html');
    expect($own->fresh()->view_uuid)->toBeNull()->and($other->fresh()->view_uuid)->toBeNull()->and($unrelated->fresh()->view_uuid)->toBe('unrelated-uuid');
});

test('erasing does not delete snapshots that only mention a longer name', function () {
    Storage::fake('local');
    $admin = make_user(UserRole::Admin);
    $user = make_user(UserRole::Member, ['first_name' => 'Ann', 'last_name' => '']);
    $log = EmailLog::create(['mailable_class' => 'X', 'status' => EmailStatus::Sent]);
    $exact = $log->recipients()->create(['user_id' => $admin->id, 'status' => EmailStatus::Sent, 'view_uuid' => 'exact-uuid']);
    $longer = $log->recipients()->create(['user_id' => $admin->id, 'status' => EmailStatus::Sent, 'view_uuid' => 'longer-uuid']);
    Storage::disk('local')->put('emails/exact-uuid.html', '<li>Ann</li>');
    Storage::disk('local')->put('emails/longer-uuid.html', '<li>Anna</li><li>Joann Lee</li>');

    erase($admin, $user, 'Ann')->assertSessionHas('status');

    Storage::disk('local')->assertMissing('emails/exact-uuid.html');
    Storage::disk('local')->assertExists('emails/longer-uuid.html');
    expect($exact->fresh()->view_uuid)->toBeNull()->and($longer->fresh()->view_uuid)->toBe('longer-uuid');
});

test('archiving a user signs them out and turns off two-factor', function () {
    $admin = make_user(UserRole::Admin);
    $user = make_user(UserRole::Member, ['two_factor_secret' => 'SECRET', 'two_factor_recovery_codes' => ['code-1'], 'two_factor_last_timestep' => 123, 'remember_token' => 'remember']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $user->id, 'ip_address' => '1.2.3.4', 'payload' => '', 'last_activity' => time()]);

    $this->actingAs($admin)->delete(route('users.destroy', $user))->assertSessionHas('status');

    $user = User::withTrashed()->find($user->id);
    expect($user->trashed())->toBeTrue()
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_last_timestep)->toBeNull()
        ->and($user->remember_token)->not->toBe('remember')
        ->and(DB::table('sessions')->where('user_id', $user->id)->exists())->toBeFalse();
});

test('a failing snapshot scan still erases the user and warns the admin', function () {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('files')->andThrow(new RuntimeException('disk gone'));
    Storage::set('local', $disk);
    $admin = make_user(UserRole::Admin);
    $user = make_user(UserRole::Member);

    erase($admin, $user)->assertRedirect(route('users.index'))->assertSessionHas('warning', fn ($s) => str_contains($s, 'could not be checked'));

    expect(User::withTrashed()->find($user->id)->email)->toBeNull();
});

test('the users list confirms that a user was erased', function () {
    $admin = make_user(UserRole::Admin);
    $user = make_user(UserRole::Member);

    $this->actingAs($admin)->followingRedirects()
        ->delete(route('users.erase', $user), ['confirm_name' => $user->name])
        ->assertOk()
        ->assertSee('Personal data erased.');
});
