<?php

namespace App\Support;

use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Copies a deployed site's SQLite database before pending migrations change it, so a migration that goes wrong can be undone.
 */
class MigrationCopy
{
    public const FOLDER = 'before-migrations';

    public const KEEP = 5;

    public const KEEP_DAYS = 14;

    public function __invoke(MigrationsStarted $event): void
    {
        // A first deploy and migrate:fresh have no earlier migrations, so there is nothing to lose.
        if ($event->method !== 'up'
            || app()->environment('local', 'testing')
            || DB::getDriverName() !== 'sqlite'
            || DB::table('migrations')->doesntExist()) {
            return;
        }

        $disk = Storage::disk('local');
        $disk->makeDirectory(self::FOLDER);

        (new SqliteBackupDumper)
            ->setDbName(DB::getDatabaseName())
            ->dumpToFile($disk->path(self::FOLDER.'/'.now()->format('Y-m-d-His').'.sqlite'));

        $disk->delete(collect($disk->files(self::FOLDER))->sort()->slice(0, -self::KEEP)->all());
    }
}
