<?php

namespace App\Console\Commands;

use App\Casts\Encrypted;
use App\Models\Attendance;
use App\Models\EmailRecipient;
use App\Models\RegisterEntry;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EncryptData extends Command
{
    public const MODELS = [User::class, RegisterEntry::class, Attendance::class, EmailRecipient::class];

    protected $signature = 'data:encrypt';

    protected $description = 'Encrypt the personal data still stored as plain text';

    public function handle(): int
    {
        $converted = 0;

        foreach (self::MODELS as $class) {
            $model = new $class;
            $columns = array_keys(array_filter($model->getCasts(), fn ($cast) => Str::startsWith($cast, Encrypted::class)));

            DB::table($model->getTable())->select(['id', ...$columns])->lazyById()->each(function ($row) use ($model, $columns, &$converted) {
                $changes = collect($columns)
                    ->filter(fn (string $column) => $row->{$column} !== null && ! Encrypted::isEncrypted($row->{$column}))
                    ->mapWithKeys(fn (string $column) => [$column => Encrypted::encode($row->{$column})])
                    ->all();

                if ($changes) {
                    DB::table($model->getTable())->where('id', $row->id)->update($changes);
                    $converted++;
                }
            });
        }

        if ($converted) {
            Log::info('Personal data encrypted', ['rows' => $converted]);
        }

        $this->info("Converted {$converted} rows.");

        return self::SUCCESS;
    }
}
