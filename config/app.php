<?php

use App\Models\User;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Readererer'),

    /*
    |--------------------------------------------------------------------------
    | Application Version
    |--------------------------------------------------------------------------
    |
    | This value is the version of your application. This value is used when
    | the framework needs to place the application's version in a notification
    | or any other location as required by the application or its packages.
    */

    'version' => is_file(base_path('VERSION')) ? trim(file_get_contents(base_path('VERSION'))) : '0.0.0',

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => env('APP_TIMEZONE', 'UTC'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

    'readererer_assume_attending' => env('READERERER_ASSUME_ATTENDING', false),
    'readererer_allow_change_to_unknown' => env('READERERER_ALLOW_CHANGE_TO_UNKNOWN', false),
    'readererer_repeating_headings' => env('READERERER_REPEATING_HEADINGS', false),
    'readererer_depping' => env('READERERER_DEPPING', false),
    'readererer_hide_past_dates' => env('READERERER_HIDE_PAST_DATES', false),
    'readererer_image_max_kilobytes' => env('READERERER_IMAGE_MAX_KILOBYTES', 10240),
    'readererer_logo' => env('READERERER_LOGO'),
    'readererer_logo_dark' => env('READERERER_LOGO_DARK'),
    'readererer_primary_color' => env('READERERER_PRIMARY_COLOR', 'green'),
    'readererer_favicon' => env('READERERER_FAVICON'),
    'readererer_terminology' => [],
    'readererer_shown_user_fields' => array_keys(User::OPTIONAL_FIELDS),
    'readererer_setup_groups' => env('READERERER_SETUP_GROUPS', true),
    'readererer_van_drivers' => env('READERERER_VAN_DRIVERS', true),
    'readererer_single_ensemble' => env('READERERER_SINGLE_ENSEMBLE', false),
    'readererer_log_emails' => env('READERERER_LOG_EMAILS', false),
    'readererer_analytics' => env('READERERER_ANALYTICS', false),
    'readererer_reminder_minutes' => env('READERERER_REMINDER_MINUTES'),
    'readererer_concert_reminders' => env('READERERER_CONCERT_REMINDERS', env('READERERER_CONCERT_REMINDER_MINUTES') ? 'custom' : 'same'),
    'readererer_concert_reminder_minutes' => env('READERERER_CONCERT_REMINDER_MINUTES'),
    'readererer_roster_reminder_time' => env('READERERER_ROSTER_REMINDER_TIME', '19:00'),
    'readererer_roster_email_wait_minutes' => env('READERERER_ROSTER_EMAIL_WAIT_MINUTES', 15),
    'readererer_after_reminders' => env('READERERER_AFTER_REMINDERS', 'nothing'),
    'readererer_two_factor' => env('READERERER_TWO_FACTOR', 'off'),
    'readererer_google_login' => env('READERERER_GOOGLE_LOGIN', false),
    'readererer_google_register_domain' => env('READERERER_GOOGLE_REGISTER_DOMAIN'),
    'readererer_google_register_role' => env('READERERER_GOOGLE_REGISTER_ROLE'),
    'readererer_abbreviate_surnames' => env('READERERER_ABBREVIATE_SURNAMES', false),
    'readererer_email_previews' => env('READERERER_EMAIL_PREVIEWS', false),
    'readererer_twenty_four_hour_clock' => env('READERERER_TWENTY_FOUR_HOUR_CLOCK', true),
    'readererer_backups' => env('READERERER_BACKUPS', false),
    'readererer_backup_time' => env('READERERER_BACKUP_TIME', '03:17'),

    'readererer_feature_flags' => [],
    'readererer_social_links' => [],

];
