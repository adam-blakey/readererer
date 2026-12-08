<?php

use App\Casts\Encrypted;
use App\Enums\AttendanceStatus;
use App\Features\EncryptPersonalData;
use App\Models\Attendance;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Pennant\Feature;

beforeEach(function () {
    GeneralSettings::applyToConfig();
});

function set_encryption(bool $enabled): void
{
    config(['app.readererer_feature_flags' => [EncryptPersonalData::class => ['enabled' => $enabled]]]);
    Feature::flushCache();
}

function stored(User $user, string $column): ?string
{
    return DB::table('users')->where('id', $user->id)->value($column);
}

test('personal data is stored in plain text while the flag is off', function () {
    $user = make_user(attributes: ['phone_number' => '07700 900123', 'date_of_birth' => '2001-02-03']);

    expect(stored($user, 'phone_number'))->toBe('07700 900123')
        ->and(Encrypted::isEncrypted(stored($user, 'date_of_birth')))->toBeFalse();
});

test('personal data is encrypted while the flag is on and reads back unchanged', function () {
    set_encryption(true);
    $user = make_user(attributes: ['emergency_contact_name' => 'Pat Jones', 'date_of_birth' => '2001-02-03']);

    expect(Encrypted::isEncrypted(stored($user, 'emergency_contact_name')))->toBeTrue()
        ->and(Encrypted::decrypt(stored($user, 'date_of_birth')))->toBe('2001-02-03');

    $user = $user->fresh();
    expect($user->emergency_contact_name)->toBe('Pat Jones')
        ->and($user->date_of_birth->format('Y-m-d'))->toBe('2001-02-03')
        ->and($user->is_over_18)->toBeTrue();
});

test('setting an unchanged value leaves the model clean', function () {
    set_encryption(true);
    $user = make_user(attributes: ['address_city' => 'Leeds', 'date_of_birth' => '2001-02-03'])->fresh();

    $user->fill(['address_city' => 'Leeds', 'date_of_birth' => '2001-02-03']);

    expect($user->isDirty())->toBeFalse();
});

test('plain values stored before the flag was turned on still read', function () {
    $user = make_user(attributes: ['address_post_code' => 'LS1 1AA']);
    set_encryption(true);

    expect($user->fresh()->address_post_code)->toBe('LS1 1AA');
});

test('a value encrypted with another key fails loudly rather than showing ciphertext', function () {
    $user = make_user();
    $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('secret');
    DB::table('users')->where('id', $user->id)->update(['phone_number' => Encrypted::PREFIX.$foreign]);

    $user->fresh()->phone_number;
})->throws(DecryptException::class);

test('ciphertext typed into a field reads back as typed instead of being decrypted', function (bool $enabled) {
    set_encryption($enabled);
    $secret = Crypt::encryptString('secret');
    $user = make_user(attributes: ['phone_number' => $secret, 'address_line1' => Encrypted::PREFIX.$secret]);

    $this->artisan('data:encrypt')->assertSuccessful();
    set_encryption(! $enabled);
    $this->artisan('data:encrypt')->assertSuccessful();

    expect($user->fresh()->phone_number)->toBe($secret)
        ->and($user->fresh()->address_line1)->toBe(Encrypted::PREFIX.$secret);
})->with([true, false]);

test('the command converts stored data to match the flag', function () {
    $user = make_user(attributes: ['phone_number' => '07700 900123']);
    $attendance = Attendance::factory()->create(['status' => AttendanceStatus::Depping, 'dep_name' => 'Sam Dep']);

    set_encryption(true);
    $this->artisan('data:encrypt')->assertSuccessful();

    expect(Encrypted::isEncrypted(stored($user, 'phone_number')))->toBeTrue()
        ->and(Encrypted::isEncrypted(DB::table('attendances')->where('id', $attendance->id)->value('dep_name')))->toBeTrue()
        ->and($attendance->fresh()->dep_name)->toBe('Sam Dep');

    set_encryption(false);
    $this->artisan('data:encrypt')->assertSuccessful();

    expect(stored($user, 'phone_number'))->toBe('07700 900123')
        ->and(DB::table('attendances')->where('id', $attendance->id)->value('dep_name'))->toBe('Sam Dep');
});

test('the flag ignores roles and ensembles because stored data is shared', function () {
    config(['app.readererer_feature_flags' => [EncryptPersonalData::class => ['enabled' => true, 'roles' => [4]]]]);
    Feature::flushCache();

    expect(Feature::active(EncryptPersonalData::class))->toBeTrue();
});

test('the command refuses to run when the settings did not load', function () {
    set_encryption(true);
    $user = make_user(attributes: ['phone_number' => '07700 900123']);
    set_encryption(false);
    Schema::drop('settings');
    app()->forgetInstance(GeneralSettings::class);
    GeneralSettings::applyToConfig();
    Log::spy();

    $this->artisan('data:encrypt')->assertFailed();

    expect(Encrypted::isEncrypted(stored($user, 'phone_number')))->toBeTrue();
    Log::shouldHaveReceived('error')->with('Personal data not converted because the settings did not load')->once();
});

test('the command skips rows it cannot decrypt and converts the rest', function () {
    $broken = make_user();
    $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('secret');
    DB::table('users')->where('id', $broken->id)->update(['phone_number' => Encrypted::PREFIX.$foreign]);
    $user = make_user(attributes: ['phone_number' => '07700 900123']);
    set_encryption(true);
    Log::spy();

    $this->artisan('data:encrypt')->expectsOutputToContain('Skipped 1 rows')->assertFailed();

    expect(Encrypted::isEncrypted(stored($user, 'phone_number')))->toBeTrue()
        ->and(stored($broken, 'phone_number'))->toBe(Encrypted::PREFIX.$foreign);
    Log::shouldHaveReceived('error')->with('Personal data could not be decrypted', ['table' => 'users', 'id' => $broken->id])->once();
});
