<?php

namespace App\Http\Controllers;

use App\Console\Commands\SendReminders;
use App\Http\Requests\UpdateSettingsRequest;
use App\Settings\GeneralSettings;
use App\Support\SystemChecks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Spatie\Backup\BackupDestination\BackupDestination;

class SettingController extends Controller
{
    private const array SWITCHES = ['assume_attending', 'allow_change_to_unknown', 'repeating_headings', 'hide_past_dates', 'depping', 'setup_groups', 'van_drivers', 'single_ensemble', 'log_emails', 'analytics', 'abbreviate_surnames', 'email_previews', 'twenty_four_hour_clock', 'google_login', 'backups'];

    // The Google secret is left out, so it is only removed through the form, which refuses that while Google login is on.
    public const array RESETTABLE = [...self::SWITCHES, 'name', 'logo', 'favicon', 'primary_color', 'image_max_kilobytes', 'reminder_minutes', 'concert_reminders', 'concert_reminder_minutes', 'roster_reminder_time', 'roster_email_wait_minutes', 'after_reminders', 'two_factor', 'terminology', 'shown_user_fields', 'social_links', 'google_client_id', 'google_register_domain', 'google_register_role', 'backup_time', 'backup_keep_days', 'backup_email', 'backup_password'];

    public function edit(GeneralSettings $settings): View
    {
        return view('settings.edit', [
            'page_name' => __('Settings'),
            'has_uploaded_logo' => filled($settings->logo),
            'has_uploaded_logo_dark' => filled($settings->logo_dark),
            'has_uploaded_favicon' => filled($settings->favicon),
            'has_google_client_secret' => filled(config('services.google.client_secret')),
            'latest_backup' => collect(config('backup.backup.destination.disks'))
                ->map(fn ($disk) => BackupDestination::create($disk, config('backup.backup.name'))->newestBackup())
                ->filter()
                ->sortByDesc(fn ($backup) => $backup->date())
                ->first(),
            'checks' => Gate::allows('edit.settings') ? SystemChecks::all() : [],
            'switch_groups' => self::switchGroups(),
        ]);
    }

    /** The settings page's switches by heading, each config key under `app.readererer_` with its label and hint. */
    public static function switchGroups(): array
    {
        return [
            __('Attendance polls') => [
                'assume_attending' => [__('Assume members are attending'), __('Members who have not replied to a poll count as attending.')],
                'allow_change_to_unknown' => [__('Allow changing a reply back to unknown'), __('Lets members clear their poll reply once they have given one.')],
                'repeating_headings' => [__('Repeat headings in polls'), __('Groups the poll by section, repeating the date headings above each group.')],
                'depping' => [__('Allow sending a dep'), __('Adds a fourth poll reply for members sending someone in their place, with the name of who is coming. A dep counts as attending.')],
                'hide_past_dates' => [__('Hide past dates in polls'), __('Leaves dates that have finished out of the poll.')],
            ],
            __('Features') => [
                'setup_groups' => [__('Use setup groups'), __('Shows setup groups, their badges and setup reminders. Turning this off hides them but keeps their data.')],
                'van_drivers' => [__('Use van drivers'), __('Shows van drivers and van driver reminders. Turning this off hides them but keeps their data.')],
                'single_ensemble' => [__('Single ensemble'), __('For a site with one ensemble: new users join it when they are created. Needs a site with at most one ensemble, and stops more being added.')],
            ],
            __('Times') => [
                'twenty_four_hour_clock' => [__('Use 24-hour times'), __('Shows and asks for times as 19:30 rather than 7:30pm.')],
            ],
            __('Seating plans') => [
                'abbreviate_surnames' => [__('Shorten surnames in seating plan PDFs'), __('Shows each member by their first name and the initials of their surname, such as "Adam B".')],
            ],
            __('Email') => [
                'log_emails' => [__('Log emails instead of sending them'), __('Writes emails to storage/logs/emails-*.log rather than sending them. Use this on test sites so members are not emailed.')],
                'email_previews' => [__('Preview emails before sending them'), __('The buttons that send an email for a date first show the email in a popup, with a button there to send it.')],
            ],
            __('Analytics') => [
                'analytics' => [__('Send analytics to Laravel Nightwatch'), __('Sends page timings, errors and logs to Laravel Nightwatch so the Readererer developers can find problems. Members appear only as an ID, and email and IP addresses are removed. Also needs the site\'s Nightwatch token.')],
            ],
        ];
    }

    public function update(UpdateSettingsRequest $request, GeneralSettings $settings): RedirectResponse
    {
        $before = $settings->toArray();
        $concert_custom = $request->validated('concert_reminders') === 'custom';
        $submitted = [
            'name' => $request->validated('name'),
            'primary_color' => $request->validated('primary_color'),
            'image_max_kilobytes' => (int) $request->validated('image_max_kilobytes'),
            'reminder_minutes' => $request->validated('reminder_hours') * 60 + $request->validated('reminder_minutes'),
            'concert_reminders' => $request->validated('concert_reminders'),
            'concert_reminder_minutes' => $concert_custom ? $request->validated('concert_reminder_hours') * 60 + $request->validated('concert_reminder_minutes') : null,
            'after_reminders' => $request->validated('after_reminders'),
            'two_factor' => $request->validated('two_factor'),
            'terminology' => array_filter($request->validated('terminology', []), 'filled') ?: null,
            'shown_user_fields' => $request->validated('shown_user_fields', []),
            'social_links' => array_filter($request->validated('social_links', []), 'filled') ?: null,
            'backup_time' => $request->validated('backup_time'),
            'backup_keep_days' => $request->filled('backup_keep_days') ? (int) $request->validated('backup_keep_days') : null,
            'backup_email' => $request->validated('backup_email'),
            'google_client_id' => $request->validated('google_client_id'),
            'google_register_domain' => strtolower((string) $request->validated('google_register_domain')) ?: null,
            'google_register_role' => $request->filled('google_register_role') ? (int) $request->validated('google_register_role') : null,
        ];

        if ($request->has('roster_reminder_time')) {
            $submitted['roster_reminder_time'] = $request->validated('roster_reminder_time');
        }

        if ($request->has('roster_email_wait_minutes')) {
            $submitted['roster_email_wait_minutes'] = (int) $request->validated('roster_email_wait_minutes');
        }

        foreach (['backup_password', 'google_client_secret'] as $secret) {
            if ($request->filled($secret)) {
                $submitted[$secret] = $request->validated($secret);
            }
        }

        foreach (self::SWITCHES as $key) {
            if ($request->has($key)) {
                $submitted[$key] = $request->boolean($key);
            }
        }

        $current = [
            'reminder_minutes' => (int) config('app.readererer_reminder_minutes'),
            'backup_email' => implode(',', (array) config('backup.notifications.mail.to')),
        ];

        foreach ($submitted as $key => $value) {
            $default = array_key_exists($key, $current) ? $current[$key] : config(GeneralSettings::CONFIG_KEYS[$key][0]);

            if (self::normalise($value) !== self::normalise($default)) {
                $settings->{$key} = $value;
            }
        }

        if ($request->boolean('remove_google_client_secret') && ! $request->filled('google_client_secret')) {
            $settings->google_client_secret = null;
        }

        foreach (GeneralSettings::IMAGES as $image) {
            $old = $settings->{$image};

            if ($request->hasFile($image) || $request->boolean('remove_'.$image)) {
                $settings->{$image} = $request->file($image)?->store('images/settings', 'public');

                if ($old) {
                    Storage::disk('public')->delete($old);
                }
            }
        }

        $settings->save();

        Log::info('Site settings saved', ['changed' => array_keys(array_filter($settings->toArray(), fn ($value, $key) => $value !== ($before[$key] ?? null), ARRAY_FILTER_USE_BOTH))]);

        return redirect()->route('settings.edit')->with('status', __('Settings saved.'));
    }

    public function reset(string $key, GeneralSettings $settings): RedirectResponse
    {
        if (in_array($key, GeneralSettings::IMAGES, true) && $settings->{$key}) {
            Storage::disk('public')->delete($settings->{$key});
        }

        $settings->{$key} = null;
        $settings->save();

        Log::info('Site setting reset', ['key' => $key]);

        return redirect()->route('settings.edit')->with('status', __('Setting reset to its default.'));
    }

    /** Compares a submitted and a current value as the form shows them: empty values match each other, lists ignore order. */
    private static function normalise(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_filter($value, 'filled');
            array_is_list($value) ? sort($value) : ksort($value);

            return $value ?: null;
        }

        return $value === null || $value === '' || $value === false ? null : (string) $value;
    }

    public function testReminder(): View
    {
        return view('settings.test-reminder', [
            'page_name' => __('Test reminder'),
            'test_reminder' => Cache::get(SendReminders::TEST_REMINDER),
            'test_reminder_result' => Cache::get(SendReminders::TEST_REMINDER_RESULT),
        ]);
    }

    public function scheduleTestReminder(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'test_reminder_at' => ['required', 'date'],
            'test_reminder_email' => ['required', 'email', 'max:255'],
        ]);
        $at = Carbon::parse($validated['test_reminder_at']);

        Cache::forever(SendReminders::TEST_REMINDER, ['at' => $at->toIso8601String(), 'email' => $validated['test_reminder_email']]);

        return redirect()->route('settings.test-reminder.create')
            ->with('status', __('Test reminder to :email scheduled for :time.', ['email' => $validated['test_reminder_email'], 'time' => $at->format('j F Y, '.time_format())]));
    }
}
