<?php

namespace App\Console\Commands;

use App\Casts\Encrypted;
use App\Features\EncryptPersonalData;
use App\Models\Attendance;
use App\Models\EmailRecipient;
use App\Models\RegisterEntry;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class EncryptData extends Command
{
    public const MODELS = [User::class, RegisterEntry::class, Attendance::class, EmailRecipient::class];

    protected $signature = 'data:encrypt';

    protected $description = 'Encrypt or decrypt the stored personal data so it matches the EncryptPersonalData feature flag';

    public function handle(): int
    {
        $encrypt = EncryptPersonalData::released();
        $converted = 0;

        foreach (self::MODELS as $class) {
            $model = new $class;
            $columns = array_keys(array_filter($model->getCasts(), fn ($cast) => Str::startsWith($cast, Encrypted::class)));

            DB::table($model->getTable())->select(['id', ...$columns])->lazyById()->each(function ($row) use ($model, $columns, $encrypt, &$converted) {
                $changes = [];

                foreach ($columns as $column) {
                    $value = $row->{$column};

                    if ($value !== null && Encrypted::isEncrypted($value) !== $encrypt) {
                        $changes[$column] = $encrypt ? Crypt::encryptString($value) : Encrypted::decrypt($value);
                    }
                }

                if ($changes) {
                    DB::table($model->getTable())->where('id', $row->id)->update($changes);
                    $converted++;
                }
            });
        }

        if ($converted) {
            Log::info($encrypt ? 'Personal data encrypted' : 'Personal data decrypted', ['rows' => $converted]);
        }

        $this->info("Converted {$converted} rows.");

        return self::SUCCESS;
    }
}
