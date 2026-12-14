<?php

use App\Casts\Encrypted;
use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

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
