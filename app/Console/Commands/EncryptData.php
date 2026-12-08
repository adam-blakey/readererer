<?php

namespace App\Console\Commands;

use App\Casts\Encrypted;
use App\Features\EncryptPersonalData;
use App\Models\Attendance;
use App\Models\EmailRecipient;
use App\Models\RegisterEntry;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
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
        if (! GeneralSettings::applied()) {
            Log::error('Personal data not converted because the settings did not load');
            $this->error('The settings did not load, so the feature flags are unknown.');

            return self::FAILURE;
        }

        $encrypt = EncryptPersonalData::released();
        $converted = 0;
        $failed = 0;

        foreach (self::MODELS as $class) {
            $model = new $class;
            $columns = array_keys(array_filter($model->getCasts(), fn ($cast) => Str::startsWith($cast, Encrypted::class)));

            DB::table($model->getTable())->select(['id', ...$columns])->lazyById()->each(function ($row) use ($model, $columns, &$converted, &$failed) {
                $changes = [];

                try {
                    foreach ($columns as $column) {
                        $value = $row->{$column};

                        if ($value !== null && Encrypted::isEncrypted($value) !== Encrypted::shouldEncrypt($plain = Encrypted::decrypt($value))) {
                            $changes[$column] = Encrypted::encode($plain);
                        }
                    }
                } catch (DecryptException) {
                    Log::error('Personal data could not be decrypted', ['table' => $model->getTable(), 'id' => $row->id]);
                    $failed++;

                    return;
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

        if ($failed) {
            $this->error("Skipped {$failed} rows that could not be decrypted.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
