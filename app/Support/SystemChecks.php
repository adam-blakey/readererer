<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Backup\Enums\Encryption;

class SystemChecks
{
    public const SCHEDULER_HEARTBEAT = 'scheduler_heartbeat';

    public const ENCRYPTION_SCAN = 'encryption_scan';

    public const ENCRYPTION_SCAN_FOUND = 'encryption_scan_found';

    public static function all(): array
    {
        return array_values(array_filter([
            self::deploymentCheck(),
            [__('The PHP curl extension is installed'), extension_loaded('curl'), __('Enable the curl extension in php.ini, which outgoing requests such as Google login, Membermojo and geocoding use.')],
            [__('allow_url_include is off'), ! self::iniEnabled('allow_url_include'), __('Set allow_url_include = Off in php.ini, so PHP cannot include code from remote URLs.')],
            [__('Debug mode is off'), ! config('app.debug'), __('Set APP_DEBUG=false in the site\'s .env, as error pages in debug mode show the configuration and secrets.')],
            [__('PHP errors are not displayed'), ! self::iniEnabled('display_errors'), __('Set display_errors = Off in php.ini, so errors are logged rather than shown to visitors.')],
            [__('PHP version is hidden'), ! self::iniEnabled('expose_php'), __('Set expose_php = Off in php.ini, so responses do not advertise the PHP version.')],
            [__('The site address uses HTTPS'), str_starts_with((string) config('app.url'), 'https://'), __('Set APP_URL in the site\'s .env to the https:// address, which links in emails use.')],
            [__('Session cookies are only sent over HTTPS'), (bool) config('session.secure'), __('Set SESSION_SECURE_COOKIE=true in the site\'s .env.')],
            [__('Uploaded images can be served'), file_exists(public_path('storage')), __('Run php artisan storage:link.')],
            [__('Storage folders are writable'), is_writable(storage_path()) && is_writable(base_path('bootstrap/cache')), __('Let the web server write to storage and bootstrap/cache.')],
            self::schedulerCheck(),
            self::emailQueueCheck(),
            self::encryptionScanCheck(),
            self::backupCheck(),
            self::databaseCheck(),
            self::redisCheck(),
        ]));
    }

    /** A release folder's name is its deployment number; VERSION is rewritten on every deploy, so its age is the deploy time. */
    public static function deploymentCheck(?string $path = null): ?array
    {
        $path ??= base_path();

        if (! is_file($path.'/VERSION')) {
            return null;
        }

        $time = Carbon::createFromTimestamp(filemtime($path.'/VERSION'), config('app.timezone'))->format('j F Y, '.time_format());
        $number = basename(dirname($path)) === 'releases' ? basename($path) : null;

        return [$number ? __('Deployment :number, deployed :time', ['number' => $number, 'time' => $time]) : __('Last deployed :time', ['time' => $time]), true, ''];
    }

    /** The heartbeat runs every minute, so the check fails once five runs in a row are missed. */
    private static function schedulerCheck(): array
    {
        $heartbeat = Cache::get(self::SCHEDULER_HEARTBEAT);
        $lastRun = $heartbeat ? Carbon::parse($heartbeat)->timezone(config('app.timezone')) : null;

        return [
            $lastRun ? __('The scheduler last ran :time', ['time' => $lastRun->format('j F Y, '.time_format())]) : __('The scheduler has not run yet'),
            (bool) $lastRun?->gte(now()->subMinutes(5)),
            __('Add a cron job running php artisan schedule:run every minute, which sends reminders and runs health checks.'),
        ];
    }

    private static function emailQueueCheck(): array
    {
        $oldest = DB::table('jobs')->min('available_at');

        return [
            __('No email has been waiting to be sent for over five minutes'),
            $oldest === null || $oldest >= now()->subMinutes(5)->timestamp,
            __('The scheduler sends queued emails, so check its cron job is running. Turn off "Queued emails" on the Feature flags page to send new emails straight away instead.'),
        ];
    }

    /** The scheduler check can pass while the scan never starts, as the heartbeat does not need proc_open and commands do. */
    private static function encryptionScanCheck(): array
    {
        $scan = Cache::get(self::ENCRYPTION_SCAN);
        $format = fn (string $time) => Carbon::parse($time)->timezone(config('app.timezone'))->format('j F Y, '.time_format());

        if (! $scan || Carbon::parse($scan)->lt(now()->subHours(26))) {
            return [
                $scan ? __('The scan for unencrypted personal data last ran :time', ['time' => $format($scan)]) : __('The scan for unencrypted personal data has not run yet'),
                false,
                __('It runs once a day from the scheduler. If it is overdue while the scheduler is running, look in the application log for why it did not start, such as PHP\'s proc_open function being disabled.'),
            ];
        }

        if ($found = Cache::get(self::ENCRYPTION_SCAN_FOUND)) {
            return [
                __('The scan for unencrypted personal data found some on :time, in :columns', ['time' => $format($found['at']), 'columns' => implode(', ', $found['columns'])]),
                false,
                __('It has been encrypted, and this clears after seven days. If it is found again, something is saving personal data without encrypting it.'),
            ];
        }

        return [__('The scan for unencrypted personal data last ran :time and found none', ['time' => $format($scan)]), true, ''];
    }

    private static function backupCheck(): ?array
    {
        if (! config('app.readererer_backups')) {
            return null;
        }

        $password = filled(config('backup.backup.password'));
        $encrypts = Encryption::from(config('backup.backup.encryption'))->shouldEncrypt();

        return [__('Backups are encrypted'), $password && $encrypts, $password
            ? __('This server\'s PHP zip extension cannot encrypt with AES-256, so backups are not encrypted.')
            : __('Set a backup password on this page, as backups contain the whole database.')];
    }

    private static function databaseCheck(): array
    {
        $config = DB::connection()->getConfig();

        if ($config['driver'] === 'sqlite') {
            return [__('The database is a SQLite file on this server'), true, ''];
        }

        return self::connectionCheck(__('The database'), $config, 'DB_SOCKET');
    }

    private static function redisCheck(): ?array
    {
        if (! in_array('redis', [config('cache.default'), config('session.driver'), config('queue.default')], true)) {
            return null;
        }

        return self::connectionCheck(__('Redis'), (new ConfigurationUrlParser)->parseConfiguration(config('database.redis.default')), 'REDIS_HOST');
    }

    private static function connectionCheck(string $service, array $config, string $socketVariable): array
    {
        $host = (string) ($config['host'] ?? '');

        if (filled($config['unix_socket'] ?? null) || ($config['scheme'] ?? null) === 'unix' || str_starts_with($host, '/') || str_starts_with($host, 'unix:')) {
            return [__(':service connects through a Unix socket', ['service' => $service]), true, ''];
        }

        $address = $host.(isset($config['port']) ? ':'.$config['port'] : '');

        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return [__(':service connects over TCP to this server (:address)', ['service' => $service, 'address' => $address]), true, ''];
        }

        return [
            __(':service connects over TCP to :address', ['service' => $service, 'address' => $address]),
            false,
            __('Connect through a Unix socket (:variable) or to this server where you can. Otherwise make sure :address only accepts encrypted connections from this server.', ['variable' => $socketVariable, 'address' => $address]),
        ];
    }

    private static function iniEnabled(string $key): bool
    {
        return ! in_array(strtolower((string) ini_get($key)), ['', '0', 'off', 'no', 'false', 'stderr'], true);
    }
}
