<?php

use App\Http\Middleware\ConfirmPasswordForSensitiveChanges;
use App\Models\EmailRecipient;
use App\Support\SystemChecks;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Schedule::command('reminders:send')->everyMinute()->withoutOverlapping(10);
Schedule::command('health:check')->everyFiveMinutes();
Schedule::command('data:encrypt')->dailyAt('04:41')->withoutOverlapping(60);
Schedule::command('cloudflare:refresh-ips')->dailyAt('03:47');
Schedule::command('membermojo:sync')->dailyAt(config('services.membermojo.time'));
foreach (['backup:run', 'backup:clean'] as $command) {
    Schedule::command($command)->dailyAt(config('app.readererer_backup_time'))->when(fn () => config('app.readererer_backups'));
}
Schedule::call(fn () => EmailRecipient::deleteSnapshots(EmailRecipient::where('created_at', '<', now()->subDays(EmailRecipient::SNAPSHOT_DAYS))))
    ->name('delete-email-snapshots')
    ->daily();
Schedule::call(fn () => ConfirmPasswordForSensitiveChanges::deleteExpiredFiles())
    ->name('delete-expired-password-confirm-files')
    ->everyTenMinutes();
Schedule::call(fn () => delete_old_files('imports', 3600))
    ->name('delete-abandoned-imports')
    ->everyTenMinutes();
Schedule::call(fn () => Cache::forever(SystemChecks::SCHEDULER_HEARTBEAT, now()->toIso8601String()))
    ->name('scheduler-heartbeat')
    ->everyMinute();
// Last, as it holds up this run for most of a minute. In-process, because the production host disables the proc_open that Schedule::command needs.
Schedule::call(fn () => Artisan::call('queue:work', ['--max-time' => 50]))
    ->name('send-queued-emails')
    ->everyMinute()
    ->withoutOverlapping(2);
