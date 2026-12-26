<?php

namespace App\Console\Commands;

use App\Casts\Encrypted;
use App\Models\Attendance;
use App\Models\EmailRecipient;
use App\Models\RegisterEntry;
use App\Models\User;
use App\Support\SystemChecks;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EncryptData extends Command
{
    public const MODELS = [User::class, RegisterEntry::class, Attendance::class, EmailRecipient::class];

    protected $signature = 'data:encrypt';

    protected $description = 'Scan the encrypted columns for plain text and encrypt it';

    public function handle(): int
    {
        $converted = 0;
        $found = [];

        foreach (self::MODELS as $class) {
            $table = (new $class)->getTable();
            $casts = self::encryptedCasts($class);

            DB::table($table)->select(['id', ...array_keys($casts)])->lazyById()->each(function ($row) use ($table, $casts, &$converted, &$found) {
                $changes = collect($casts)
                    ->filter(fn (string $cast, string $column) => $row->{$column} !== null && ! self::isEncrypted($cast, $row->{$column}))
                    ->map(fn (string $cast, string $column) => self::isLaravelCast($cast) ? Crypt::encryptString($row->{$column}) : Encrypted::encode($row->{$column}))
                    ->all();

                if ($changes) {
                    DB::table($table)->where('id', $row->id)->update($changes);
                    $converted++;

                    foreach (array_keys($changes) as $column) {
                        $found["{$table}.{$column}"] = ($found["{$table}.{$column}"] ?? 0) + 1;
                    }
                }
            });
        }

        if ($converted) {
            Log::warning('Plain text found in encrypted columns, now encrypted', ['rows' => $converted, 'columns' => $found]);
            Cache::put(SystemChecks::ENCRYPTION_SCAN_FOUND, ['at' => now()->toIso8601String(), 'columns' => array_keys($found)], now()->addDays(7));
        }

        Cache::forever(SystemChecks::ENCRYPTION_SCAN, now()->toIso8601String());

        $this->info("Converted {$converted} rows.");

        return self::SUCCESS;
    }

    /** @return array<string, string> Each encrypted column's cast. */
    public static function encryptedCasts(string $class): array
    {
        return array_filter((new $class)->getCasts(), fn (string $cast) => Str::startsWith($cast, Encrypted::class) || self::isLaravelCast($cast));
    }

    private static function isLaravelCast(string $cast): bool
    {
        return Str::startsWith($cast, 'encrypted');
    }

    private static function isEncrypted(string $cast, string $value): bool
    {
        return self::isLaravelCast($cast) ? Encrypter::appearsEncrypted($value) : Encrypted::isEncrypted($value);
    }
}
