<?php

use App\Casts\Encrypted;
use App\Console\Commands\EncryptData;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

function stored(User $user, string $column): ?string
{
    return DB::table('users')->where('id', $user->id)->value($column);
}

test('personal data is encrypted and reads back unchanged', function () {
    $user = make_user(attributes: ['emergency_contact_name' => 'Pat Jones', 'date_of_birth' => '2001-02-03']);

    expect(Encrypted::isEncrypted(stored($user, 'emergency_contact_name')))->toBeTrue()
        ->and(Encrypted::decrypt(stored($user, 'date_of_birth')))->toBe('2001-02-03');

    $user = $user->fresh();
    expect($user->emergency_contact_name)->toBe('Pat Jones')
        ->and($user->date_of_birth->format('Y-m-d'))->toBe('2001-02-03')
        ->and($user->is_over_18)->toBeTrue();
});

test('setting an unchanged value leaves the model clean', function () {
    $user = make_user(attributes: ['address_city' => 'Leeds', 'date_of_birth' => '2001-02-03'])->fresh();

    $user->fill(['address_city' => 'Leeds', 'date_of_birth' => '2001-02-03']);

    expect($user->isDirty())->toBeFalse();
});

test('plain values stored before encryption still read', function () {
    $user = make_user();
    DB::table('users')->where('id', $user->id)->update(['address_post_code' => 'LS1 1AA']);

    expect($user->fresh()->address_post_code)->toBe('LS1 1AA');
});

test('a value encrypted with another key fails loudly rather than showing ciphertext', function () {
    $user = make_user();
    $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('secret');
    DB::table('users')->where('id', $user->id)->update(['phone_number' => Encrypted::PREFIX.$foreign]);

    $user->fresh()->phone_number;
})->throws(DecryptException::class);

test('ciphertext typed into a field reads back as typed instead of being decrypted', function () {
    $secret = Crypt::encryptString('secret');
    $user = make_user(attributes: ['phone_number' => $secret, 'address_line1' => Encrypted::PREFIX.$secret]);

    $this->artisan('data:encrypt')->assertSuccessful();

    expect($user->fresh()->phone_number)->toBe($secret)
        ->and($user->fresh()->address_line1)->toBe(Encrypted::PREFIX.$secret);
});

test('the command encrypts data stored as plain text and leaves encrypted data alone', function () {
    $user = make_user();
    $attendance = Attendance::factory()->create(['status' => AttendanceStatus::Depping]);
    DB::table('users')->where('id', $user->id)->update(['phone_number' => '07700 900123']);
    DB::table('attendances')->where('id', $attendance->id)->update(['dep_name' => 'Sam Dep']);
    $other = make_user();
    $foreign = Encrypted::PREFIX.(new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('secret');
    DB::table('users')->where('id', $other->id)->update(['phone_number' => $foreign]);

    $this->artisan('data:encrypt')->expectsOutputToContain('Converted 2 rows')->assertSuccessful();

    expect(Encrypted::isEncrypted(stored($user, 'phone_number')))->toBeTrue()
        ->and($user->fresh()->phone_number)->toBe('07700 900123')
        ->and(Encrypted::isEncrypted(DB::table('attendances')->where('id', $attendance->id)->value('dep_name')))->toBeTrue()
        ->and($attendance->fresh()->dep_name)->toBe('Sam Dep')
        ->and(stored($other, 'phone_number'))->toBe($foreign);
});

test('the scan encrypts two-factor secrets stored as plain text and logs which columns held plain text, not the values', function () {
    $user = make_user(attributes: ['two_factor_secret' => 'KEPTSECRET']);
    $kept = stored($user, 'two_factor_secret');
    $plain = make_user();
    DB::table('users')->where('id', $plain->id)->update([
        'two_factor_secret' => 'PLAINSECRET',
        'two_factor_recovery_codes' => json_encode(['plain-code']),
        'phone_number' => '07700 900123',
    ]);
    Log::spy();

    $this->artisan('data:encrypt')->expectsOutputToContain('Converted 1 rows')->assertSuccessful();
    $this->artisan('data:encrypt')->expectsOutputToContain('Converted 0 rows')->assertSuccessful();

    expect(stored($plain, 'two_factor_secret'))->not->toContain('PLAINSECRET')
        ->and($plain->fresh()->two_factor_secret)->toBe('PLAINSECRET')
        ->and($plain->fresh()->two_factor_recovery_codes)->toBe(['plain-code'])
        ->and(stored($user, 'two_factor_secret'))->toBe($kept);
    Log::shouldHaveReceived('warning')->once()->with('Plain text found in encrypted columns, now encrypted', [
        'rows' => 1,
        'columns' => ['users.phone_number' => 1, 'users.two_factor_secret' => 1, 'users.two_factor_recovery_codes' => 1],
    ]);
});

test('the scan covers every model with an encrypted column', function () {
    $models = collect(File::files(app_path('Models')))
        ->map(fn ($file) => 'App\\Models\\'.$file->getFilenameWithoutExtension())
        ->filter(fn (string $class) => EncryptData::encryptedCasts($class) !== []);

    expect($models->values()->all())->toEqualCanonicalizing(EncryptData::MODELS);
});

test('the scan is scheduled once a day', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'data:encrypt'));

    expect($event?->expression)->toBe('41 4 * * *')
        ->and($event->expiresAt)->toBe(60);
});
