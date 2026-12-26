<?php

use App\Casts\Encrypted;
use App\Enums\AttendanceStatus;
use App\Enums\EmailStatus;
use App\Enums\RegisterStatus;
use App\Enums\UserRole;
use App\Mail\AttendanceListMail;
use App\Models\Attendance;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\RegisterEntry;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

/*
 * These tests damage stored values behind the models' backs and record what the site then does.
 * The lists of failing pages describe today's behaviour: shorten them when a page learns to cope.
 */

const DAMAGED = 'damaged ciphertext';
const TWO_FACTOR_SECRET = 'JBSWY3DPEHPK3PXP';

function damage(string $stored): string
{
    $middle = intdiv(strlen($stored), 2);

    return substr_replace($stored, $stored[$middle] === 'A' ? 'B' : 'A', $middle, 1);
}

function corrupt(string $table, int $id, string $column, mixed $value = DAMAGED): mixed
{
    $row = DB::table($table)->where('id', $id);
    $value = $value === DAMAGED ? damage($row->value($column)) : $value;
    $row->update([$column => $value]);

    return $value;
}

function corrupt_setting(string $name, string $payload = DAMAGED): void
{
    $setting = DB::table('settings')->where('name', $name);
    $setting->update(['payload' => $payload === DAMAGED ? json_encode(damage(json_decode($setting->value('payload')))) : $payload]);
    app()->forgetInstance(GeneralSettings::class);
}

function two_factor_member(): User
{
    return make_user(attributes: [
        'username' => 'someone',
        'password' => 'correct horse battery',
        'two_factor_secret' => TWO_FACTOR_SECRET,
        'two_factor_recovery_codes' => ['aaaa-bbbb'],
    ]);
}

function log_in_as_someone(): TestResponse
{
    return test()->post(route('login'), ['username' => 'someone', 'password' => 'correct horse battery']);
}

test('a corrupted value breaks only the pages that read it', function (string $table, string $column, mixed $value, array $failing) {
    config([
        'app.debug' => false,
        'app.readererer_depping' => true,
        'app.readererer_setup_groups' => true,
        'app.readererer_shown_user_fields' => ['phone_number', 'date_of_birth'],
    ]);
    $admin = make_user(UserRole::Admin);
    $member = make_user(attributes: ['phone_number' => '07700 900123', 'date_of_birth' => '2001-02-03']);
    $ensemble = Ensemble::factory()->create();
    join_ensemble($member, $ensemble);
    $setupGroup = SetupGroup::factory()->create();
    $member->setup_groups()->attach($setupGroup);
    $term = Term::factory()->create();
    $termDate = make_term_date($term);
    $termDate->update(['setup_group_id' => $setupGroup->id]);
    $row = ['user_id' => $member->id, 'ensemble_id' => $ensemble->id, 'term_date_id' => $termDate->id];
    $emailLog = EmailLog::create([
        'term_date_id' => $termDate->id,
        'mailable_class' => AttendanceListMail::class,
        'mailable_args' => ['ensemble_id' => $ensemble->id],
        'subject' => 'Attendance',
        'status' => EmailStatus::from(1),
        'sent_by_user_id' => $admin->id,
    ]);
    $ids = [
        'users' => $member->id,
        'ensembles' => $ensemble->id,
        'term_dates' => $termDate->id,
        'setup_groups' => $setupGroup->id,
        'attendances' => Attendance::factory()->create([...$row, 'status' => AttendanceStatus::Depping, 'dep_name' => 'Sam Dep'])->id,
        'register_entries' => RegisterEntry::create([...$row, 'status' => RegisterStatus::Late, 'notes' => 'Bus was late'])->id,
        'email_logs' => $emailLog->id,
        'email_recipients' => $emailLog->recipients()->create(['user_id' => $member->id, 'name' => 'Pat', 'email' => 'pat@example.com', 'status' => EmailStatus::from(1)])->id,
    ];

    $stored = corrupt($table, $ids[$table], $column, $value);

    $responses = collect([
        'users' => route('users.index'),
        'user' => route('users.show', $member),
        'edit user' => route('users.edit', $member),
        'dashboard' => route('dashboard'),
        'members' => route('ensembles.members.index', $ensemble),
        'date' => route('term-dates.show', $termDate),
        'register' => route('attendance.register.show', [$ensemble, $termDate]),
        'poll' => route('attendance.poll.show', [$ensemble, $term]),
        'setup groups' => route('setupgroups.index'),
    ])->map(fn (string $url) => $this->actingAs($admin)->get($url));

    expect($responses->reject->isOk()->keys()->all())->toBe($failing);

    if (Encrypted::isEncrypted((string) $stored)) {
        $responses->each->assertDontSee($stored);
    }
})->with([
    'encrypted phone number' => ['users', 'phone_number', DAMAGED, ['users', 'user', 'edit user']],
    'encrypted date of birth' => ['users', 'date_of_birth', DAMAGED, ['users', 'user', 'edit user']],
    'encrypted two-factor secret' => ['users', 'two_factor_secret', 'not ciphertext', []],
    'encrypted dep name' => ['attendances', 'dep_name', DAMAGED, ['dashboard', 'date', 'register', 'poll']],
    'encrypted register note' => ['register_entries', 'notes', DAMAGED, ['register']],
    'encrypted email recipient' => ['email_recipients', 'name', DAMAGED, ['dashboard', 'date']],
    'text that is not UTF-8' => ['users', 'phone_number', "07700\xff", []],
    'role' => ['users', 'role', 99, ['users', 'user', 'edit user', 'dashboard', 'members', 'date', 'setup groups']],
    'attendance status' => ['attendances', 'status', 99, ['dashboard', 'date', 'register', 'poll']],
    'register status' => ['register_entries', 'status', 99, ['register']],
    'colour' => ['setup_groups', 'color', 'no colour', ['members', 'date', 'register', 'poll', 'setup groups']],
    'date' => ['users', 'member_since', 'not a date', ['user']],
    'start time' => ['term_dates', 'start_datetime', 'not a date', ['dashboard', 'date', 'register', 'poll']],
    'JSON user settings' => ['users', 'settings', '{"a":', []],
    'JSON seat rows' => ['ensembles', 'seat_row_names', '{"a":', []],
    'JSON email arguments' => ['email_logs', 'mailable_args', '{"a":', []],
]);

test('a corrupted encrypted value cannot be overwritten until it is cleared, and the refused save changes nothing', function () {
    $user = make_user(attributes: ['phone_number' => '07700 900123', 'address_city' => 'Leeds']);
    $stored = corrupt('users', $user->id, 'phone_number');
    $save = fn () => $user->fresh()->update(['address_city' => 'York', 'phone_number' => '07700 900456']);

    expect($save)->toThrow(DecryptException::class)
        ->and(DB::table('users')->where('id', $user->id)->value('phone_number'))->toBe($stored)
        ->and($user->fresh()->address_city)->toBe('Leeds');

    corrupt('users', $user->id, 'phone_number', null);
    $save();

    expect($user->fresh()->phone_number)->toBe('07700 900456')
        ->and($user->fresh()->address_city)->toBe('York');
});

test('other fields of a user with a corrupted encrypted value can still be saved', function () {
    $user = make_user(attributes: ['phone_number' => '07700 900123']);
    $stored = corrupt('users', $user->id, 'phone_number');

    $user->fresh()->update(['address_city' => 'York']);

    expect($user->fresh()->address_city)->toBe('York')
        ->and(DB::table('users')->where('id', $user->id)->value('phone_number'))->toBe($stored);
});

test('the scan takes ciphertext with a damaged marker for plain text, but keeps it recoverable', function () {
    $user = make_user(attributes: ['phone_number' => '07700 900123']);
    $ciphertext = DB::table('users')->where('id', $user->id)->value('phone_number');
    $stored = corrupt('users', $user->id, 'phone_number', 'X'.substr($ciphertext, 1));

    $this->artisan('data:encrypt')->expectsOutputToContain('Converted 1 rows')->assertSuccessful();

    expect($user->fresh()->phone_number)->toBe($stored)
        ->and(Encrypted::decrypt('e'.substr($user->fresh()->phone_number, 1)))->toBe('07700 900123');
});

test('a corrupted two-factor secret does not let a password alone log in', function (string $value) {
    $user = two_factor_member();
    corrupt('users', $user->id, 'two_factor_secret', $value);

    log_in_as_someone();

    $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
    $this->post(route('two-factor.verify'), ['code' => app(Google2FA::class)->getCurrentOtp(TWO_FACTOR_SECRET)]);
    $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
    $this->post(route('two-factor.verify'), ['code' => 'aaaa-bbbb']);
    $this->get(route('dashboard'))->assertOk();
})->with(['damaged' => DAMAGED, 'not ciphertext' => 'not ciphertext', 'emptied' => '']);

test('corrupted recovery codes let no one in and leave the authenticator app working', function () {
    $user = two_factor_member();
    corrupt('users', $user->id, 'two_factor_recovery_codes');

    log_in_as_someone();

    $this->post(route('two-factor.verify'), ['code' => 'aaaa-bbbb']);
    $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
    $this->post(route('two-factor.verify'), ['code' => app(Google2FA::class)->getCurrentOtp(TWO_FACTOR_SECRET)]);
    $this->get(route('dashboard'))->assertOk();
});

test('a corrupted password hash lets no one in until an admin sets a new password', function (string $value) {
    $user = make_user(attributes: ['username' => 'someone', 'password' => 'correct horse battery']);
    corrupt('users', $user->id, 'password', $value);

    log_in_as_someone();
    $this->assertGuest();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('users.password', $user), ['password' => 'correct horse battery', 'password_confirmation' => 'correct horse battery'])
        ->assertRedirect(route('users.show', $user));
    auth()->logout();

    log_in_as_someone();
    $this->assertAuthenticatedAs($user);
})->with(['damaged' => DAMAGED, 'not a hash' => 'not a hash', 'emptied' => '']);

test('a corrupted encrypted setting stops the site rather than leaving it on the defaults', function () {
    $settings = app(GeneralSettings::class);
    $settings->backup_password = 'correct horse battery';
    $settings->save();
    corrupt_setting('backup_password');

    GeneralSettings::applyToConfig();
})->throws(DecryptException::class);

test('a setting of the wrong type stops the site rather than leaving it on the defaults', function () {
    corrupt_setting('reminder_minutes', '"soon"');

    GeneralSettings::applyToConfig();
})->throws(TypeError::class);

test('a setting whose JSON is broken falls back to its default without an error', function () {
    config(['app.readererer_two_factor' => 'off']);
    $settings = app(GeneralSettings::class);
    $settings->two_factor = 'enforce';
    $settings->save();
    corrupt_setting('two_factor', '"enforc');

    GeneralSettings::applyToConfig();

    expect(config('app.readererer_two_factor'))->toBe('off')
        ->and(GeneralSettings::applied())->toBeTrue();
});
