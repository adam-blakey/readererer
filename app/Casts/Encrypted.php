<?php

namespace App\Casts;

use App\Support\UnreadableDate;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;

/**
 * Encrypts the attribute, and reads both encrypted and plain values,
 * so rows stored before encryption keep working until the `data:encrypt` command converts them.
 */
class Encrypted implements CastsAttributes
{
    public const string PREFIX = 'encrypted:';

    public function __construct(private readonly ?string $type = null) {}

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

        if ($value instanceof UnreadableDate) {
            return $value->stored;
        }

        $plain = $this->type === 'date' ? Date::parse($value)->format('Y-m-d') : (string) $value;
        $current = $attributes[$key] ?? null;

        // Encrypting again gives new ciphertext, so keep the stored value to leave an unchanged attribute clean.
        // A form posts back what it showed, so the unreadable text also leaves the value it stands for in place.
        if ($current !== null && self::isEncrypted($current) && rescue(fn () => self::decrypt($current), __('[unreadable]'), false) === $plain) {
            return $current;
        }

        return self::encode($plain);
    }

    public static function encode(string $plain): string
    {
        return self::PREFIX.Crypt::encryptString($plain);
    }

    public static function decrypt(string $value): string
    {
        return self::isEncrypted($value) ? Crypt::decryptString(substr($value, strlen(self::PREFIX))) : $value;
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }
}
