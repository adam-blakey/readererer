<?php

namespace App\Support;

use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;

/**
 * Copies a deployed site's database, a SQLite file or MySQL as SQL, before pending migrations change it, so a migration that goes wrong can be undone.
 */
class MigrationCopy
{
    public const string FOLDER = 'before-migrations';

    public const int KEEP = 5;

    public const int KEEP_DAYS = 14;

    public function __invoke(MigrationsStarted $event): void
    {
        $extension = ['sqlite' => 'sqlite', 'mysql' => 'sql', 'mariadb' => 'sql'][DB::getDriverName()] ?? null;

        // A first deploy and migrate:fresh have no earlier migrations, so there is nothing to lose.
        if ($event->method !== 'up'
            || app()->environment('local', 'testing')
            || $extension === null
            || DB::table('migrations')->doesntExist()) {
            return;
        }

        $disk = Storage::disk('local');
        $disk->makeDirectory(self::FOLDER);

        DbDumperFactory::createFromConnection(DB::getDefaultConnection())
            ->dumpToFile($disk->path(self::FOLDER.'/'.now()->format('Y-m-d-His').'.'.$extension));

        $disk->delete(collect($disk->files(self::FOLDER))->sort()->slice(0, -self::KEEP)->all());
    }
}
