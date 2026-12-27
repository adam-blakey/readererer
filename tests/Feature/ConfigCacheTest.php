<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

test('caching the config leaves out saved settings, which still apply on top of it', function () {
    $folder = storage_path('framework/testing/config-cache-'.uniqid());
    File::ensureDirectoryExists($folder);
    File::put($folder.'/database.sqlite', '');
    $artisan = fn (string ...$command) => Process::path(base_path())
        ->env(['DB_DATABASE' => $folder.'/database.sqlite', 'APP_CONFIG_CACHE' => $folder.'/config.php'])
        ->run([PHP_BINARY, 'artisan', ...$command])
        ->throw()
        ->output();
    $save = fn (string $password) => $artisan('tinker', '--execute=$s = app(App\Settings\GeneralSettings::class); $s->membermojo_password = '.$password.'; $s->save();');
    $read = fn () => $artisan('tinker', '--execute=echo json_encode([app()->configurationIsCached(), config("services.membermojo.password")]);');

    try {
        $artisan('migrate', '--force');
        $save('"made-up-password"');
        $artisan('config:cache');

        expect(File::get($folder.'/config.php'))->toContain("'membermojo' =>")->not->toContain('made-up-password')
            ->and($read())->toContain('[true,"made-up-password"]');

        $save('null');

        expect($read())->toContain('[true,null]');
    } finally {
        File::deleteDirectory($folder);
    }
});
