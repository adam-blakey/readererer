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
use App\Traits\ToleratesCorruption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

/*
 * These tests damage stored values behind the models' backs: only the damaged field may become unreadable,
 * its stored value stays until it is given a new one, and no check that reads it may be skipped.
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

test('a corrupted value takes down no page and shows as unreadable', function (string $table, string $column, mixed $value, array $unreadable_on) {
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

    $feed = calendar_feed_url($member);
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

    $responses['feed'] = $this->get($feed);

    expect($responses->reject->isOk()->keys()->all())->toBe([])
        ->and($responses->filter(fn (TestResponse $response) => str_contains($response->getContent(), '[unreadable]'))->keys()->all())->toBe($unreadable_on);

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
    'role' => ['users', 'role', 99, []],
    'role that is not a number' => ['users', 'role', 'x', []],
    'attendance status' => ['attendances', 'status', 99, []],
    'register status' => ['register_entries', 'status', 99, []],
    'colour' => ['setup_groups', 'color', 'no colour', []],
    'date' => ['users', 'member_since', 'not a date', ['user']],
    'start time' => ['term_dates', 'start_datetime', 'not a date', ['dashboard', 'date', 'register', 'poll']],
    'arrival time' => ['term_dates', 'arrival_time', 'not a time', []],
    'timestamp' => ['attendances', 'created_at', 'not a date', ['date', 'poll']],
    'JSON user settings' => ['users', 'settings', '{"a":', []],
    'JSON seat rows' => ['ensembles', 'seat_row_names', '{"a":', []],
    'JSON email arguments' => ['email_logs', 'mailable_args', '{"a":', []],
]);

test('every model tolerates corruption', function () {
    $models = collect(File::files(app_path('Models')))->map(fn ($file) => 'App\\Models\\'.$file->getFilenameWithoutExtension());

    expect($models->reject(fn (string $class) => in_array(ToleratesCorruption::class, class_uses($class), true))->all())->toBe([]);
});

test('a corrupted enum reads as its blank or least privileged case', function () {
    expect(UserRole::cases()[0])->toBe(UserRole::Guest)
        ->and(AttendanceStatus::cases()[0])->toBe(AttendanceStatus::Unknown)
        ->and(RegisterStatus::cases()[0])->toBe(RegisterStatus::Unmarked)
        ->and(EmailStatus::cases()[0])->toBe(EmailStatus::Pending);

    $admin = make_user(UserRole::Admin);
    corrupt('users', $admin->id, 'role', 99);

    expect($admin->fresh()->role)->toBe(UserRole::Guest);
    $this->actingAs($admin->fresh())->get(route('users.index'))->assertForbidden();
});

test('a corrupted date of birth does not make a member over 18', function () {
    $user = make_user(attributes: ['date_of_birth' => '1980-01-01']);
    corrupt('users', $user->id, 'date_of_birth');

    expect($user->fresh()->is_over_18)->toBeFalse();
});

test('a corrupted value is logged once with where it is and not what it holds', function () {
    $user = make_user(attributes: ['phone_number' => '07700 900123']);
    corrupt('users', $user->id, 'phone_number');
    Log::spy();

    $user->fresh()->phone_number;
    $user->fresh()->phone_number;

    Log::shouldHaveReceived('error')->once()->with('A stored value is corrupted and cannot be read', ['column' => 'users.phone_number', 'id' => $user->id]);
});

test('saving the edit form keeps an unreadable value until it is given a new one', function () {
    config(['app.readererer_shown_user_fields' => ['phone_number', 'date_of_birth']]);
    $user = make_user(attributes: ['phone_number' => '07700 900123', 'date_of_birth' => '2001-02-03']);
    $phone = corrupt('users', $user->id, 'phone_number');
    $birth = corrupt('users', $user->id, 'date_of_birth');
    $save = fn (array $fields) => $this->actingAs(make_user(UserRole::Admin))->put(route('users.update', $user), [
        'first_name' => 'New', 'last_name' => 'Name', 'username' => $user->username, 'email' => $user->email, 'role' => $user->role->value, ...$fields,
    ])->assertSessionHasNoErrors()->assertRedirect(route('users.show', $user));

    $save(['phone_number' => '[unreadable]', 'date_of_birth' => '']);

    $row = DB::table('users')->find($user->id);
    expect($row->first_name)->toBe('New')
        ->and($row->phone_number)->toBe($phone)
        ->and($row->date_of_birth)->toBe($birth);

    $save(['phone_number' => '07700 900456', 'date_of_birth' => '2002-03-04']);

    expect($user->fresh()->phone_number)->toBe('07700 900456')
        ->and($user->fresh()->date_of_birth->format('Y-m-d'))->toBe('2002-03-04');
});

test('an unreadable value can still be erased', function () {
    $user = make_user(attributes: ['phone_number' => '07700 900123', 'date_of_birth' => '2001-02-03']);
    corrupt('users', $user->id, 'phone_number');
    corrupt('users', $user->id, 'date_of_birth');

    $user->fresh()->update(['phone_number' => null, 'date_of_birth' => null]);

    $row = DB::table('users')->find($user->id);
    expect($row->phone_number)->toBeNull()->and($row->date_of_birth)->toBeNull();
});

test('a corrupted plain date survives other changes and can be replaced', function () {
    $termDate = make_term_date();
    corrupt('term_dates', $termDate->id, 'start_datetime', 'not a date');

    $termDate->fresh()->update(['time_tbc' => true]);
    expect(DB::table('term_dates')->where('id', $termDate->id)->value('start_datetime'))->toBe('not a date');

    $termDate->fresh()->update(['time_tbc' => false, 'start_datetime' => '2027-01-02 19:00']);
    expect($termDate->fresh()->start_datetime->format('Y-m-d H:i'))->toBe('2027-01-02 19:00');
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

test('a corrupted last login date does not skip the two-factor check', function () {
    corrupt('users', two_factor_member()->id, 'last_login_at', 'not a date');

    log_in_as_someone();

    $this->get(route('dashboard'))->assertRedirect(route('two-factor.challenge'));
});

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

test('a corrupted setting falls back to its default and leaves the others applied', function (string $name, string $payload) {
    config(['app.readererer_reminder_minutes' => 15]);
    $settings = app(GeneralSettings::class);
    $settings->name = 'Riverside Band';
    $settings->reminder_minutes = 60;
    $settings->google_client_secret = 'secret';
    $settings->save();
    corrupt_setting($name, $payload);

    GeneralSettings::applyToConfig();

    expect(GeneralSettings::applied())->toBeTrue()
        ->and(config('app.name'))->toBe('Riverside Band')
        ->and(config('app.readererer_reminder_minutes'))->toBe($name === 'reminder_minutes' ? 15 : 60);
    $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))->assertOk();
})->with([
    'encrypted' => ['google_client_secret', DAMAGED],
    'wrong type' => ['reminder_minutes', '"soon"'],
    'broken JSON' => ['reminder_minutes', '{"a":'],
]);

test('saving another setting keeps an unreadable secret until it is given a new value', function () {
    $settings = app(GeneralSettings::class);
    $settings->google_client_secret = 'secret';
    $settings->save();
    corrupt_setting('google_client_secret');
    $payload = fn () => DB::table('settings')->where('name', 'google_client_secret')->value('payload');
    $stored = $payload();

    app(GeneralSettings::class)->fill(['name' => 'Riverside Band'])->save();
    expect($payload())->toBe($stored);

    app(GeneralSettings::class)->fill(['google_client_secret' => 'new secret'])->save();
    app()->forgetInstance(GeneralSettings::class);
    expect(app(GeneralSettings::class)->google_client_secret)->toBe('new secret');
});

test('no backup is written unencrypted because its password is corrupted', function () {
    $settings = app(GeneralSettings::class);
    $settings->backups = true;
    $settings->backup_password = 'correct horse battery';
    $settings->save();
    GeneralSettings::applyToConfig();
    expect(config('app.readererer_backups'))->toBeTrue();

    corrupt_setting('backup_password');
    GeneralSettings::applyToConfig();

    expect(config('app.readererer_backups'))->toBeFalse();
});
