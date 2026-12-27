<?php

use App\Http\Middleware\ConfirmPasswordForSensitiveChanges;
use App\Models\EmailRecipient;
use App\Support\MigrationCopy;
use App\Support\SystemChecks;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Schedule::command() starts a new process, which needs proc_open, and the host disables it.
$schedule = fn (string $command): CallbackEvent => Schedule::call(function () use ($command) {
    if (Artisan::call($command) !== 0) {
        throw new RuntimeException("Scheduled command [$command] failed.");
    }
})->name($command);

$schedule('reminders:send')->everyMinute()->withoutOverlapping(10);
$schedule('health:check')->everyFiveMinutes();
$schedule('data:encrypt')->dailyAt('04:41')->withoutOverlapping(60);
$schedule('cloudflare:refresh-ips')->dailyAt('03:47');
$schedule('membermojo:sync')->dailyAt(config('services.membermojo.time'));
foreach (['backup:run', 'backup:clean'] as $command) {
    $schedule($command)->dailyAt(config('app.readererer_backup_time'))->when(fn () => config('app.readererer_backups'));
}
Schedule::call(fn () => EmailRecipient::deleteSnapshots(EmailRecipient::query()->where('created_at', '<', now()->subDays(EmailRecipient::SNAPSHOT_DAYS))))
    ->name('delete-email-snapshots')
    ->daily();
Schedule::call(fn () => ConfirmPasswordForSensitiveChanges::deleteExpiredFiles())
    ->name('delete-expired-password-confirm-files')
    ->everyTenMinutes();
Schedule::call(fn () => delete_old_files('imports', 3600))
    ->name('delete-abandoned-imports')
    ->everyTenMinutes();
Schedule::call(fn () => delete_old_files(MigrationCopy::FOLDER, MigrationCopy::KEEP_DAYS * 86400))
    ->name('delete-old-migration-copies')
    ->daily();
Schedule::call(fn () => Cache::forever(SystemChecks::SCHEDULER_HEARTBEAT, now()->toIso8601String()))
    ->name('scheduler-heartbeat')
    ->everyMinute();
// Last, as it holds up this run for most of a minute. In-process, because the production host disables the proc_open that Schedule::command needs.
Schedule::call(fn () => Artisan::call('queue:work', ['--max-time' => 50]))
    ->name('send-queued-emails')
    ->everyMinute()
    ->withoutOverlapping(2);
