<?php

namespace App\Settings;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteDatabaseDoesNotExistException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Spatie\LaravelSettings\Settings;

/**
 * A null setting falls back to its config value, which comes from .env.
 */
class GeneralSettings extends Settings
{
    public const array IMAGES = ['logo', 'logo_dark', 'favicon'];

    public const array CONFIG_KEYS = [
        'name' => ['app.name', 'mail.from.name'],
        'logo' => ['app.readererer_logo'],
        'logo_dark' => ['app.readererer_logo_dark'],
        'favicon' => ['app.readererer_favicon'],
        'primary_color' => ['app.readererer_primary_color'],
        'assume_attending' => ['app.readererer_assume_attending'],
        'allow_change_to_unknown' => ['app.readererer_allow_change_to_unknown'],
        'repeating_headings' => ['app.readererer_repeating_headings'],
        'depping' => ['app.readererer_depping'],
        'hide_past_dates' => ['app.readererer_hide_past_dates'],
        'image_max_kilobytes' => ['app.readererer_image_max_kilobytes'],
        'terminology' => ['app.readererer_terminology'],
        'shown_user_fields' => ['app.readererer_shown_user_fields'],
        'setup_groups' => ['app.readererer_setup_groups'],
        'van_drivers' => ['app.readererer_van_drivers'],
        'single_ensemble' => ['app.readererer_single_ensemble'],
        'log_emails' => ['app.readererer_log_emails'],
        'analytics' => ['app.readererer_analytics'],
        'reminder_minutes' => ['app.readererer_reminder_minutes'],
        'concert_reminders' => ['app.readererer_concert_reminders'],
        'concert_reminder_minutes' => ['app.readererer_concert_reminder_minutes'],
        'roster_reminder_time' => ['app.readererer_roster_reminder_time'],
        'roster_email_wait_minutes' => ['app.readererer_roster_email_wait_minutes'],
        'after_reminders' => ['app.readererer_after_reminders'],
        'two_factor' => ['app.readererer_two_factor'],
        'google_login' => ['app.readererer_google_login'],
        'google_client_id' => ['services.google.client_id'],
        'google_client_secret' => ['services.google.client_secret'],
        'google_register_domain' => ['app.readererer_google_register_domain'],
        'google_register_role' => ['app.readererer_google_register_role'],
        'feature_flags' => ['app.readererer_feature_flags'],
        'social_links' => ['app.readererer_social_links'],
        'abbreviate_surnames' => ['app.readererer_abbreviate_surnames'],
        'membermojo_shortname' => ['services.membermojo.shortname'],
        'membermojo_email' => ['services.membermojo.email'],
        'membermojo_password' => ['services.membermojo.password'],
        'membermojo_overwrite' => ['services.membermojo.overwrite'],
        'membermojo_cookies' => ['services.membermojo.cookies'],
        'membermojo_status' => ['services.membermojo.status'],
        'membermojo_time' => ['services.membermojo.time'],
        'email_previews' => ['app.readererer_email_previews'],
        'twenty_four_hour_clock' => ['app.readererer_twenty_four_hour_clock'],
        'backups' => ['app.readererer_backups'],
        'backup_time' => ['app.readererer_backup_time'],
        'backup_keep_days' => ['backup.cleanup.default_strategy.keep_all_backups_for_days'],
        'backup_email' => ['backup.notifications.mail.to'],
        'backup_password' => ['backup.backup.password'],
    ];

    public const array AFTER_REMINDERS = ['nothing', 'follow_up', 'lock'];

    public const array CONCERT_REMINDERS = ['same', 'off', 'custom'];

    public const array TWO_FACTOR = ['off', 'encourage', 'enforce'];

    public const array SOCIAL_NETWORKS = [
        'facebook' => ['Facebook', 'facebook-square'],
        'instagram' => ['Instagram', 'instagram'],
        'youtube' => ['YouTube', 'youtube'],
        'x' => ['X', 'twitter'],
    ];

    public const array TERMS = [
        'rehearsal' => 'rehearsals',
        'concert' => 'concerts',
        'ensemble' => 'ensembles',
        'term' => 'terms',
        'member' => 'members',
        'setup group' => 'setup groups',
        'van driver' => 'van drivers',
    ];

    public ?string $name;

    public ?string $logo;

    public ?string $logo_dark;

    public ?string $favicon;

    public ?string $primary_color;

    public ?bool $assume_attending;

    public ?bool $allow_change_to_unknown;

    public ?bool $repeating_headings;

    public ?bool $depping;

    public ?bool $hide_past_dates;

    public ?int $image_max_kilobytes;

    public ?array $terminology;

    public ?array $shown_user_fields;

    public ?bool $setup_groups;

    public ?bool $van_drivers;

    public ?bool $single_ensemble;

    public ?bool $log_emails;

    public ?bool $analytics;

    public ?int $reminder_minutes;

    public ?string $concert_reminders;

    public ?int $concert_reminder_minutes;

    public ?string $roster_reminder_time;

    public ?int $roster_email_wait_minutes;

    public ?string $after_reminders;

    public ?string $two_factor;

    public ?bool $google_login;

    public ?string $google_client_id;

    public ?string $google_client_secret;

    public ?string $google_register_domain;

    public ?int $google_register_role;

    public ?array $feature_flags;

    public ?array $social_links;

    public ?bool $abbreviate_surnames;

    public ?string $membermojo_shortname;

    public ?string $membermojo_email;

    public ?string $membermojo_password;

    public ?bool $membermojo_overwrite;

    public ?array $membermojo_cookies;

    public ?array $membermojo_status;

    public ?string $membermojo_time;

    public ?bool $email_previews;

    public ?bool $twenty_four_hour_clock;

    public ?bool $backups;

    public ?string $backup_time;

    public ?int $backup_keep_days;

    public ?string $backup_email;

    public ?string $backup_password;

    public static function group(): string
    {
        return 'general';
    }

    public static function encrypted(): array
    {
        return ['google_client_secret', 'membermojo_password', 'membermojo_cookies', 'backup_password'];
    }

    private static bool $applied = false;

    private static bool $skipped = false;

    public static function applied(): bool
    {
        return self::$applied;
    }

    /** Runs the callback with applyToConfig() doing nothing, so an app booted in it has only the config files' values. */
    public static function withoutApplying(Closure $callback): mixed
    {
        self::$skipped = true;

        try {
            return $callback();
        } finally {
            self::$skipped = false;
        }
    }

    public static function applyToConfig(): void
    {
        if (self::$skipped) {
            return;
        }

        self::$applied = false;

        try {
            $instance = app(static::class);
            $settings = $instance->toArray();
        } catch (SQLiteDatabaseDoesNotExistException|MissingSettings) {
            return; // Not migrated yet, e.g. during the first deploy.
        } catch (QueryException $exception) {
            $reachable = rescue(fn () => (bool) DB::connection()->getPdo(), false, false);

            if ($reachable && rescue(fn () => Schema::hasTable('settings'), true, false)) {
                throw $exception;
            }

            return;
        }

        foreach (array_filter($settings, fn ($value) => $value !== null) as $key => $value) {
            if (in_array($key, self::IMAGES, true)) {
                $value = Storage::disk('public')->url($value);
            }

            foreach (self::CONFIG_KEYS[$key] as $config_key) {
                config([$config_key => $value]);
            }
        }

        // Without its password a backup would be written unencrypted.
        if (in_array('backup_password', $instance->getRepository()->unreadable, true)) {
            config(['app.readererer_backups' => false]);
        }

        self::$applied = true;
    }
}
