<?php

namespace App\Casts;

use App\Features\EncryptPersonalData;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;

/**
 * Encrypts the attribute while EncryptPersonalData is on, and reads both encrypted and plain values,
 * so the `data:encrypt` command can convert stored rows whenever the flag changes.
 */
class Encrypted implements CastsAttributes
{
    public const PREFIX = 'encrypted:';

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
        if ($current !== null && self::decrypt($current) === $plain && self::isEncrypted($current) === self::shouldEncrypt($plain)) {
            return $current;
        }

        return self::encode($plain);
    }

    public static function encode(string $plain): string
    {
        return self::shouldEncrypt($plain) ? self::PREFIX.Crypt::encryptString($plain) : $plain;
    }

    public static function decrypt(string $value): string
    {
        return self::isEncrypted($value) ? Crypt::decryptString(substr($value, strlen(self::PREFIX))) : $value;
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    // Typed text that starts with the prefix is encrypted too, so it is never decrypted as if this cast had written it.
    public static function shouldEncrypt(string $plain): bool
    {
        return EncryptPersonalData::released() || self::isEncrypted($plain);
    }
}
