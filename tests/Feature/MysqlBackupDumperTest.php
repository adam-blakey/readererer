<?php

use App\Support\MigrationCopy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    if (! getenv('TEST_MYSQL_URL')) {
        $this->markTestSkipped('Set TEST_MYSQL_URL, such as mysql://root:root@127.0.0.1, to test against a MySQL server.');
    }

    Storage::fake('local');
    $this->database = 'dumper_'.Str::lower(Str::random(8));
    config(['database.connections.site' => ['url' => getenv('TEST_MYSQL_URL'), 'database' => null] + config('database.connections.mysql')]);
    DB::connection('site')->statement("CREATE DATABASE {$this->database}");
    DB::purge('site');
    config(['database.connections.site.url' => getenv('TEST_MYSQL_URL').'/'.$this->database]);
});

afterEach(function () {
    if (isset($this->database)) {
        DB::connection('site')->statement("DROP DATABASE {$this->database}");
        DB::purge('site');
    }
});

test('the copy made before a migration puts a MySQL database back as it was', function () {
    $site = DB::connection('site');
    $schema = Schema::connection('site');
    Artisan::call('migrate:install', ['--database' => 'site']);
    $site->table('migrations')->insert(['migration' => 'earlier', 'batch' => 1]);
    $schema->create('groups', function ($table) {
        $table->id();
        $table->string('name');
    });
    $schema->create('members', function ($table) {
        $table->id();
        $table->foreignId('group_id')->constrained();
        $table->longText('notes')->nullable();
        $table->string('notes_hash')->virtualAs('md5(notes)');
        $table->timestamp('joined_at')->nullable();
    });
    $hostile = "x`; DROP TABLE members; --'";
    $schema->create($hostile, function ($table) use ($hostile) {
        $table->id();
        $table->string("$hostile column");
    });
    $site->table($hostile)->insert(["$hostile column" => "€\\'); DELETE FROM members; -- "]);
    $site->table('groups')->insert(['id' => 5, 'name' => "O'Hara \\ \"Brass\" 🎻\r\n; -- "]);
    $site->table('members')->insert(['id' => 1, 'group_id' => 5, 'notes' => null, 'joined_at' => null]);
    $site->table('members')->insert(['id' => 2, 'group_id' => 5, 'notes' => str_repeat('long ', 150_000), 'joined_at' => '2026-07-01 19:30:00']);
    $site->table('members')->insert(['id' => 3, 'group_id' => 5, 'notes' => '', 'joined_at' => '2026-12-01 19:30:00']);
    $site->table('members')->insert(['id' => 4, 'group_id' => 5, 'notes' => "zero \0 byte'", 'joined_at' => null]);
    $rows = fn () => collect(['groups', 'members', 'migrations', $hostile])->map(fn ($table) => DB::connection('site')->table($table)->orderBy('id')->get()->all());
    $before = $rows();

    $folder = sys_get_temp_dir().'/'.$this->database;
    File::ensureDirectoryExists($folder);
    File::put("$folder/2026_01_01_000000_break_members.php", '<?php return new class extends Illuminate\Database\Migrations\Migration {
        public function up(): void { Illuminate\Support\Facades\DB::table("members")->delete(); Illuminate\Support\Facades\Schema::dropColumns("groups", "name"); }
    };');
    $this->app['env'] = 'production';
    Artisan::call('migrate', ['--database' => 'site', '--path' => $folder, '--realpath' => true, '--force' => true]);
    File::deleteDirectory($folder);
    expect($site->table('members')->count())->toBe(0);

    $copies = Storage::disk('local')->files(MigrationCopy::FOLDER);
    expect($copies)->toHaveCount(1)->and($copies[0])->toEndWith('.sql');
    $copy = Storage::disk('local')->get($copies[0]);
    expect($copy)->not->toContain('DELETE FROM members');
    expect(fn () => $site->unprepared($copy))->toThrow(QueryException::class, 'already exists');
    $schema->dropAllTables();
    $site->unprepared($copy);
    DB::purge('site');

    expect($rows())->toEqual($before)
        ->and(Schema::connection('site')->getForeignKeys('members'))->toHaveCount(1);
});
