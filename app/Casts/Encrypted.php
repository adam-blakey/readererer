<?php

namespace App\Casts;

use App\Features\EncryptPersonalData;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;

/**
 * Encrypts the attribute while EncryptPersonalData is on, and reads both encrypted and plain values,
 * so the `data:encrypt` command can convert stored rows whenever the flag changes.
 */
class Encrypted implements CastsAttributes
{
    public function __construct(private ?string $type = null) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        $plain = self::decrypt($value);

        return $this->type === 'date' ? Date::parse($plain)->startOfDay() : $plain;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $plain = $this->type === 'date' ? Date::parse($value)->format('Y-m-d') : (string) $value;
        $current = $attributes[$key] ?? null;

        // Encrypting again gives new ciphertext, so keep the stored value to leave an unchanged attribute clean.
        if ($current !== null && self::decrypt($current) === $plain && self::isEncrypted($current) === EncryptPersonalData::released()) {
            return $current;
        }

        return self::encode($plain);
    }

    public static function encode(string $plain): string
    {
        return EncryptPersonalData::released() ? Crypt::encryptString($plain) : $plain;
    }

    public static function decrypt(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException $exception) {
            if (self::isEncrypted($value)) {
                throw $exception;
            }

            return $value;
        }
    }

    public static function isEncrypted(string $value): bool
    {
        $payload = json_decode(base64_decode($value, true) ?: '', true);

        return is_array($payload) && isset($payload['iv'], $payload['value'], $payload['mac']);
    }
}
