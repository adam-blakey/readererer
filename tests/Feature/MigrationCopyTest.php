<?php

use App\Support\MigrationCopy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->folder = sys_get_temp_dir().'/migration-copy-'.uniqid();
    File::ensureDirectoryExists($this->folder);
    File::put($this->folder.'/site.sqlite', '');
    config(['database.connections.site' => ['driver' => 'sqlite', 'database' => $this->folder.'/site.sqlite', 'prefix' => '']]);
    $this->app['env'] = 'production';
});

afterEach(function () {
    DB::purge('site');
    File::deleteDirectory($this->folder);
});

function migrate_site(string $folder, string $table): void
{
    File::put("$folder/".now()->format('Y_m_d_His')."_create_{$table}_table.php", "<?php return new class extends Illuminate\\Database\\Migrations\\Migration {
        public function up(): void { Illuminate\\Support\\Facades\\Schema::create('$table', fn (\$table) => \$table->id()); }
    };");
    Artisan::call('migrate', ['--database' => 'site', '--path' => $folder, '--realpath' => true, '--force' => true]);
}

test('a deployed database is copied before migrations change it, but not when there is nothing to migrate or to lose', function () {
    migrate_site($this->folder, 'first');
    expect(Storage::disk('local')->files(MigrationCopy::FOLDER))->toBe([]);

    $this->travel(1)->minutes();
    migrate_site($this->folder, 'second');
    $copies = Storage::disk('local')->files(MigrationCopy::FOLDER);
    expect($copies)->toHaveCount(1)
        ->and(Schema::connection('site')->hasTable('second'))->toBeTrue();

    config(['database.connections.copied' => ['driver' => 'sqlite', 'database' => Storage::disk('local')->path($copies[0]), 'prefix' => '']]);
    expect(Schema::connection('copied')->hasTable('first'))->toBeTrue()
        ->and(Schema::connection('copied')->hasTable('second'))->toBeFalse();

    $this->travel(1)->minutes();
    Artisan::call('migrate', ['--database' => 'site', '--path' => $this->folder, '--realpath' => true, '--force' => true]);
    expect(Storage::disk('local')->files(MigrationCopy::FOLDER))->toHaveCount(1);
});

test('only the newest copies are kept, and none for longer than two weeks', function () {
    foreach (range(1, MigrationCopy::KEEP + 2) as $i) {
        $this->travel(1)->minutes();
        migrate_site($this->folder, "table_$i");
    }

    $copies = Storage::disk('local')->files(MigrationCopy::FOLDER);
    expect($copies)->toHaveCount(MigrationCopy::KEEP)
        ->and($copies)->toContain(MigrationCopy::FOLDER.'/'.now()->format('Y-m-d-His').'.sqlite');

    $sweep = fn () => collect(app(Schedule::class)->events())->firstWhere('description', 'delete-old-migration-copies')->run(app());
    $this->travel(MigrationCopy::KEEP_DAYS - 1)->days();
    $sweep();
    expect(Storage::disk('local')->files(MigrationCopy::FOLDER))->toHaveCount(MigrationCopy::KEEP);

    $this->travel(2)->days();
    $sweep();
    expect(Storage::disk('local')->files(MigrationCopy::FOLDER))->toBe([]);
});

test('a development database is not copied', function () {
    $this->app['env'] = 'local';
    migrate_site($this->folder, 'first');
    $this->travel(1)->minutes();
    migrate_site($this->folder, 'second');

    expect(Storage::disk('local')->files(MigrationCopy::FOLDER))->toBe([]);
});
