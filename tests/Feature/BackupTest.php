<?php

use App\Enums\UserRole;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;

test('the settings page shows the latest backup', function () {
    Storage::fake('local');
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('settings.edit'))->assertSee('No backups yet.');

    Storage::disk('local')->put('readererer/2026-11-20-03-17-00.zip', str_repeat('x', 2048));

    $this->actingAs($admin)->get(route('settings.edit'))->assertSee('Latest backup: 20 Nov 2026 03:17 (2 KB).');
});

test('a backup zips a copy of the SQLite database without the sqlite3 command', function () {
    Storage::fake('local');
    $database = tempnam(sys_get_temp_dir(), 'backup-test');
    $pdo = new PDO('sqlite:'.$database);
    $pdo->exec("CREATE TABLE locations (name TEXT); INSERT INTO locations VALUES ('Town Hall')");
    config(['database.connections.sqlite.database' => $database, 'backup.backup.source.databases' => ['sqlite']]);

    $this->artisan('backup:run', ['--disable-notifications' => true])->assertSuccessful();

    $zips = Storage::disk('local')->files('readererer');
    expect($zips)->toHaveCount(1);

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($zips[0]));
    $dump = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->first(fn ($name) => str_ends_with($name, '.sqlite'));
    $copy = tempnam(sys_get_temp_dir(), 'backup-copy');
    file_put_contents($copy, $zip->getFromName($dump));

    expect(new PDO('sqlite:'.$copy)->query('SELECT name FROM locations')->fetchColumn())->toBe('Town Hall');

    unlink($database);
    unlink($copy);
});

test('a backup is encrypted with the password and includes uploaded images and email snapshots', function () {
    Storage::fake('local');
    Storage::fake('public');
    Storage::disk('public')->put('images/users/photo.jpg', 'photo');
    Storage::disk('local')->put('emails/snapshot.html', '<p>Hello</p>');
    config([
        'backup.backup.source.databases' => [],
        'backup.backup.source.files.include' => [Storage::disk('public')->path(''), Storage::disk('local')->path('emails')],
        'backup.backup.source.files.relative_path' => dirname(Storage::disk('public')->path('')),
        'backup.backup.password' => 'correct horse battery',
    ]);

    $this->artisan('backup:run', ['--disable-notifications' => true])->assertSuccessful();

    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path(Storage::disk('local')->files('readererer')[0]));
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i));
    $snapshot = $names->first(fn ($name) => str_ends_with($name, 'emails/snapshot.html'));

    expect($names->contains(fn ($name) => str_ends_with($name, 'images/users/photo.jpg')))->toBeTrue()
        ->and($snapshot)->not->toBeNull()
        ->and($zip->statName($snapshot)['encryption_method'])->toBe(ZipArchive::EM_AES_256)
        ->and($zip->getFromName($snapshot))->toBeFalse();

    $zip->setPassword('correct horse battery');

    expect($zip->getFromName($snapshot))->toBe('<p>Hello</p>');
});

test('backups are scheduled daily at the backup time and only while they are on', function () {
    [$hour, $minute] = array_map('intval', explode(':', config('app.readererer_backup_time')));
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command, 'backup:run') || str_contains($event->command, 'backup:clean'));

    expect($events)->toHaveCount(2)
        ->and($events->every(fn ($event) => $event->expression === "$minute $hour * * *"))->toBeTrue();

    config(['app.readererer_backups' => false]);
    expect($events->contains(fn ($event) => $event->filtersPass(app())))->toBeFalse();

    config(['app.readererer_backups' => true]);
    expect($events->every(fn ($event) => $event->filtersPass(app())))->toBeTrue();
});
