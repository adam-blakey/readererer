<?php

use App\Enums\UserRole;
use App\Features\DelayedRosterEmails;
use App\Features\RosterReminderTime;
use App\Models\TermDate;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;

beforeEach(function () {
    Storage::fake('public');
});

function settings_payload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Riverside Band',
        'image_max_kilobytes' => 4096,
        'assume_attending' => '1',
        'allow_change_to_unknown' => '0',
        'repeating_headings' => '1',
        'depping' => '1',
        'hide_past_dates' => '1',
        'reminder_hours' => '48',
        'reminder_minutes' => '30',
        'concert_reminders' => 'custom',
        'concert_reminder_hours' => '72',
        'after_reminders' => 'lock',
        'two_factor' => 'encourage',
        'terminology' => ['rehearsal' => 'practice', 'rehearsals' => 'practices', 'concert' => ''],
    ], $overrides);
}

function reload_settings(): void
{
    GeneralSettings::applyToConfig();
    app('translator')->setLoaded([]);
}

test('an admin can save the settings and they override the config', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload())
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('settings.edit'));

    reload_settings();

    expect(config('app.name'))->toBe('Riverside Band')
        ->and(config('mail.from.name'))->toBe('Riverside Band')
        ->and(config('app.readererer_image_max_kilobytes'))->toBe(4096)
        ->and(config('app.readererer_assume_attending'))->toBeTrue()
        ->and(config('app.readererer_allow_change_to_unknown'))->toBeFalse()
        ->and(config('app.readererer_repeating_headings'))->toBeTrue()
        ->and(config('app.readererer_depping'))->toBeTrue()
        ->and(config('app.readererer_hide_past_dates'))->toBeTrue()
        ->and(config('app.readererer_reminder_minutes'))->toBe(48 * 60 + 30)
        ->and(config('app.readererer_concert_reminder_minutes'))->toBe(72 * 60)
        ->and(config('app.readererer_after_reminders'))->toBe('lock')
        ->and(config('app.readererer_two_factor'))->toBe('encourage')
        ->and(config('app.readererer_terminology'))->toBe(['rehearsal' => 'practice', 'rehearsals' => 'practices']);
});

test('concert reminders can follow rehearsals, be off or use their own time', function (string $mode, array $input, ?int $minutes, int $expected) {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['concert_reminders' => $mode, 'reminder_hours' => '2', 'reminder_minutes' => '0'] + $input))
        ->assertSessionHasNoErrors();
    reload_settings();

    expect(config('app.readererer_concert_reminders'))->toBe($mode)
        ->and(config('app.readererer_concert_reminder_minutes'))->toBe($minutes)
        ->and(TermDate::reminderMinutes(true))->toBe($expected)
        ->and(TermDate::reminderMinutes(false))->toBe(120);
})->with([
    'same' => ['same', ['concert_reminder_hours' => '5'], null, 120],
    'off' => ['off', [], null, 0],
    'custom' => ['custom', ['concert_reminder_hours' => '1', 'concert_reminder_minutes' => '15'], 75, 75],
]);

test('custom concert reminders need a time of at least a minute', function (array $input) {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['concert_reminders' => 'custom'] + $input))
        ->assertSessionHasErrors('concert_reminder_hours');
})->with([
    'empty' => [['concert_reminder_hours' => '', 'concert_reminder_minutes' => '']],
    'zero' => [['concert_reminder_hours' => '0', 'concert_reminder_minutes' => '0']],
]);

test('concert reminders must be one of the three modes', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['concert_reminders' => 'sometimes']))
        ->assertSessionHasErrors('concert_reminders');
});

test('the poll can only be locked once a reminder time is entered', function (array $input, bool $allowed) {
    $response = $this->actingAs(make_user(UserRole::Admin))
        ->from(route('settings.edit'))
        ->put(route('settings.update'), settings_payload(['reminder_hours' => '', 'reminder_minutes' => '0', 'after_reminders' => 'lock'] + $input));

    $allowed ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('after_reminders');
})->with([
    'no time' => [['concert_reminders' => 'same'], false],
    'a hidden concert time' => [['concert_reminders' => 'off', 'concert_reminder_hours' => '5'], false],
    'a concert time' => [['concert_reminders' => 'custom', 'concert_reminder_hours' => '5'], true],
]);

test('the settings page disables locking the poll, and says why, while there is no reminder time', function (int $minutes, bool $disabled) {
    config(['app.readererer_reminder_minutes' => $minutes, 'app.readererer_concert_reminders' => 'same']);

    $html = $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))->assertOk()->getContent();

    expect(preg_match('/<option value="lock"[^>]*\bdisabled\b/', $html) === 1)->toBe($disabled)
        ->and(preg_match('/id="poll-lock-hint"\s+hidden/', $html) === 1)->toBe(! $disabled);
})->with([[0, true], [90, false]]);

test('the concert reminder time field is hidden unless the mode is custom', function (string $mode, bool $hidden) {
    config(['app.readererer_concert_reminders' => $mode]);

    $html = $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))->assertOk()->getContent();

    expect($html)->toContain('data-show-when="concert_reminders" data-show-values="custom"')
        ->and(preg_match('/data-show-values="custom"\s+hidden/', $html) === 1)->toBe($hidden);
})->with([['same', true], ['off', true], ['custom', false]]);

test('saved settings show on the settings page', function () {
    $admin = make_user(UserRole::Admin);
    $this->actingAs($admin)->put(route('settings.update'), settings_payload());

    reload_settings();

    $this->actingAs($admin)->get(route('settings.edit'))
        ->assertOk()
        ->assertSee('value="Riverside Band"', false)
        ->assertSee('name="reminder_hours" type="number" value="48"', false)
        ->assertSee('name="reminder_minutes" type="number" value="30"', false)
        ->assertSee('value="practices"', false);
});

test('the wording setting renames words in translated text', function () {
    app(GeneralSettings::class)->fill(['terminology' => ['rehearsal' => 'practice', 'rehearsals' => 'practices', 'member' => 'player', 'concert' => 'gig']])->save();
    reload_settings();

    expect(__('Next rehearsal'))->toBe('Next practice')
        ->and(__('Upcoming rehearsals and concerts'))->toBe('Upcoming practices and concerts')
        ->and(__('Remove :member from :ensemble?', ['member' => 'Alice', 'ensemble' => 'Concert Band']))
        ->toBe('Remove Alice from Concert Band?');
});

test('an admin can upload, replace and remove the :dataset', function (string $setting, Closure $url) {
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload([$setting => UploadedFile::fake()->image('first.png')]))
        ->assertSessionHasNoErrors();
    $first = app(GeneralSettings::class)->{$setting};
    Storage::disk('public')->assertExists($first);

    reload_settings();
    expect($url())->toEndWith('/storage/'.$first);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload([$setting => UploadedFile::fake()->image('second.png')]));
    $second = app(GeneralSettings::class)->{$setting};
    Storage::disk('public')->assertMissing($first);
    Storage::disk('public')->assertExists($second);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['remove_'.$setting => '1']));
    Storage::disk('public')->assertMissing($second);
    expect(app(GeneralSettings::class)->{$setting})->toBeNull();
})->with([
    'logo' => ['logo', fn () => logo_url()],
    'dark theme logo' => ['logo_dark', fn () => logo_dark_url()],
]);

test('settings reject unknown words and invalid values', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload([
            'name' => '',
            'image_max_kilobytes' => 0,
            'terminology' => ['piece' => 'tune'],
            'primary_color' => 'magenta',
        ]))
        ->assertSessionHasErrors(['name', 'image_max_kilobytes', 'terminology', 'primary_color']);

    expect(DB::table('settings')->where('payload', '!=', 'null')->count())->toBe(0);
});

test('moderators and admins see the settings link', function () {
    $this->actingAs(make_user(UserRole::Member))->get(route('dashboard'))
        ->assertDontSee('href="'.route('settings.edit').'"', false);
    $this->actingAs(make_user(UserRole::Moderator))->get(route('dashboard'))
        ->assertSee('href="'.route('settings.edit').'"', false);
    $this->actingAs(make_user(UserRole::Admin))->get(route('dashboard'))
        ->assertSee('href="'.route('settings.edit').'"', false);
});

test('the settings page links to ensembles, instrument families, terms and setup groups', function () {
    $response = $this->actingAs(make_user(UserRole::Moderator))->get(route('settings.edit'))->assertOk();

    foreach (['ensembles.index', 'instrumentfamilys.index', 'terms.index', 'setupgroups.index'] as $route) {
        $response->assertSee('href="'.route($route).'"', false);
    }
});

test('moderators see the settings read-only', function () {
    $this->actingAs(make_user(UserRole::Moderator))->get(route('settings.edit'))
        ->assertSee('<fieldset class="card-body" disabled', false)
        ->assertDontSee('Save settings')
        ->assertDontSee('Import from Pollererer');

    $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))
        ->assertDontSee('<fieldset class="card-body" disabled', false)
        ->assertSee('Save settings');
});

test('deploys link public/storage to the public disk', function () {
    foreach (['.cpanel.yml', '.cpanel-release.sh', '.github/actions/deploy-ssh/action.yml', 'deploy.php'] as $file) {
        expect(file_get_contents(base_path($file)))->toContain('ln -sfn ../storage/app/public public/storage');
    }
});

test('every member detail is shown until the setting is saved', function () {
    expect(make_user()->getVisible())->toContain('phone_number', 'emergency_contact_name', 'is_over_18');
});

test('unticked member details are left out of the member pages and keep their saved values', function () {
    $admin = make_user(UserRole::Admin);
    $member = make_user(UserRole::Member, ['phone_number' => '01234 567890', 'date_of_birth' => '1990-01-01']);

    $this->actingAs($admin)
        ->put(route('settings.update'), settings_payload(['shown_user_fields' => ['address', 'emergency_contact', 'has_photo_permission', 'is_gift_aiding_subs']]))
        ->assertSessionHasNoErrors();
    reload_settings();

    expect($member->getVisible())->toContain('address_line1')->not->toContain('phone_number', 'is_over_18');

    $this->actingAs($admin)->get(route('users.show', $member))
        ->assertOk()
        ->assertDontSee('01234 567890')
        ->assertDontSee(__('Over 18'))
        ->assertSee(__('Address'))
        ->assertDontSee(__('No additional info available'));

    foreach ([route('users.create'), route('users.edit', $member)] as $url) {
        $this->actingAs($admin)->get($url)
            ->assertOk()
            ->assertDontSee('name="phone_number"', false)
            ->assertDontSee('name="date_of_birth"', false)
            ->assertSee('name="address_line1"', false);
    }

    $this->actingAs($admin)->patch(route('users.update', $member), [
        'first_name' => $member->first_name,
        'last_name' => $member->last_name,
        'email' => $member->email,
        'role' => $member->role->value,
    ])->assertSessionHasNoErrors();

    expect($member->fresh()->phone_number)->toBe('01234 567890');
});

test('unticking every member detail hides them all', function () {
    $admin = make_user(UserRole::Admin);
    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['setup_groups' => '0']))->assertSessionHasNoErrors();
    reload_settings();

    expect(User::shownFields())->toBe([]);

    $member = make_user();
    $this->actingAs($member)->get(route('users.show', $member))
        ->assertOk()
        ->assertSee(__('No additional info available'));
});

test('only known member details can be shown', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['shown_user_fields' => ['password']]))
        ->assertSessionHasErrors('shown_user_fields.0');
});

test('the email logging switch is saved to the config', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['log_emails' => '1']))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_log_emails'))->toBeTrue();
});

test('the analytics switch is saved to the config', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['analytics' => '1']))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_analytics'))->toBeTrue();
});

test('the abbreviate surnames switch is saved to the config', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['abbreviate_surnames' => '1']))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_abbreviate_surnames'))->toBeTrue();
});

test('the 24-hour times switch is on by default and is saved to the config', function () {
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('settings.edit'))
        ->assertSee('name="twenty_four_hour_clock" type="checkbox" value="1" checked', false);

    $this->actingAs($admin)
        ->put(route('settings.update'), settings_payload(['twenty_four_hour_clock' => '0']))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_twenty_four_hour_clock'))->toBeFalse();
});

test('the email previews switch is saved to the config', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['email_previews' => '1']))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_email_previews'))->toBeTrue();
});

test('saving the settings logs which settings changed but not their values', function () {
    Log::spy();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['google_client_id' => 'secret-client-id']))
        ->assertSessionHasNoErrors();

    Log::shouldHaveReceived('info')->with('Site settings saved', Mockery::on(
        fn (array $context) => in_array('google_client_id', $context['changed'], true) && ! str_contains(json_encode($context), 'secret-client-id')
    ))->once();
});

test('the featured colour themes every page and the maintenance illustration', function () {
    $admin = make_user(UserRole::Admin);
    $this->actingAs($admin)
        ->put(route('settings.update'), settings_payload(['primary_color' => 'red']))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_primary_color'))->toBe('red');
    $this->actingAs($admin)->get(route('settings.edit'))
        ->assertSee('data-bs-theme-primary="red"', false)
        ->assertSee('name="primary_color" type="radio" value="red" checked', false);

    Route::get('/test-unavailable', fn () => abort(503));
    $this->get('/test-unavailable')
        ->assertStatus(503)
        ->assertSee('data-bs-theme-primary="red"', false)
        ->assertSee('class="tblr-illustrations-primary"', false);
});

test('the Google login settings are saved, with the client secret encrypted', function () {
    $admin = make_user(UserRole::Admin);
    $google = [
        'google_login' => '1',
        'google_client_id' => 'client-id',
        'google_client_secret' => 'client-secret',
        'google_register_domain' => 'Example.org',
        'google_register_role' => (string) UserRole::Member->value,
    ];

    $this->actingAs($admin)->put(route('settings.update'), settings_payload($google))->assertSessionHasNoErrors();

    $stored = DB::table('settings')->where('name', 'google_client_secret')->value('payload');
    reload_settings();

    expect($stored)->not->toContain('client-secret')
        ->and(config('app.readererer_google_login'))->toBeTrue()
        ->and(config('services.google.client_id'))->toBe('client-id')
        ->and(config('services.google.client_secret'))->toBe('client-secret')
        ->and(config('app.readererer_google_register_domain'))->toBe('example.org')
        ->and(config('app.readererer_google_register_role'))->toBe(UserRole::Member->value);

    $this->actingAs($admin)->get(route('settings.edit'))->assertDontSee('client-secret');

    $this->actingAs($admin)
        ->put(route('settings.update'), settings_payload(['google_client_secret' => ''] + $google))
        ->assertSessionHasNoErrors();
    reload_settings();

    expect(config('services.google.client_secret'))->toBe('client-secret');
});

test('Google login needs a client ID and secret, and registration needs both a domain and a role', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['google_login' => '1', 'google_register_domain' => 'example.org']))
        ->assertSessionHasErrors(['google_client_id', 'google_client_secret', 'google_register_role']);

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['google_register_domain' => '@example.org', 'google_register_role' => (string) UserRole::Ensemble->value]))
        ->assertSessionHasErrors(['google_register_domain', 'google_register_role']);
});

test('the Google login section links to the Google Cloud console pages for OAuth clients', function () {
    $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))
        ->assertSee('href="https://console.cloud.google.com/auth/clients/create"', false)
        ->assertSee('href="https://console.cloud.google.com/auth/clients"', false)
        ->assertSee('<code>'.route('google.callback').'</code>', false);
});

test('an admin can upload and remove the favicon', function () {
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['favicon' => UploadedFile::fake()->image('icon.png')]))
        ->assertSessionHasNoErrors();
    $path = app(GeneralSettings::class)->favicon;
    Storage::disk('public')->assertExists($path);

    reload_settings();
    expect(favicon_url())->toEndWith('/storage/'.$path);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['remove_favicon' => '1']));
    Storage::disk('public')->assertMissing($path);
    expect(app(GeneralSettings::class)->favicon)->toBeNull();
});

test('an admin saves social links, and empty ones are dropped', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['social_links' => ['facebook' => 'https://facebook.com/riverside', 'x' => '']]))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_social_links'))->toBe(['facebook' => 'https://facebook.com/riverside'])
        ->and(app(GeneralSettings::class)->social_links)->toBe(['facebook' => 'https://facebook.com/riverside']);

    $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))
        ->assertOk()
        ->assertSee('name="social_links[facebook]" placeholder="https://" type="url" value="https://facebook.com/riverside"', false)
        ->assertSee('name="social_links[instagram]"', false);
});

test('social links must be https web addresses for a known network', function (array $links, string $error) {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['social_links' => $links]))
        ->assertSessionHasErrors($error);
})->with([
    'plain http' => [['facebook' => 'http://facebook.com/riverside'], 'social_links.facebook'],
    'javascript' => [['instagram' => 'javascript:alert(1)'], 'social_links.instagram'],
    'not a url' => [['youtube' => 'riverside band'], 'social_links.youtube'],
    'unknown network' => [['myspace' => 'https://myspace.com/riverside'], 'social_links'],
]);

test('saving social links logs the setting name but not the addresses', function () {
    Log::spy();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['social_links' => ['x' => 'https://x.com/riverside']]))
        ->assertSessionHasNoErrors();

    Log::shouldHaveReceived('info')->with('Site settings saved', Mockery::on(
        fn (array $context) => in_array('social_links', $context['changed'], true) && ! str_contains(json_encode($context), 'riverside')
    ))->once();
});

test('an admin saves the backup settings and they override the config', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['backups' => '1', 'backup_time' => '6:05pm', 'backup_keep_days' => '14', 'backup_email' => 'backups@example.org', 'backup_password' => 'correct horse battery']))
        ->assertSessionHasNoErrors();

    $stored = DB::table('settings')->where('name', 'backup_password')->value('payload');
    GeneralSettings::applyToConfig();

    expect($stored)->not->toContain('correct horse battery')
        ->and(config('backup.backup.password'))->toBe('correct horse battery');

    expect(config('app.readererer_backups'))->toBeTrue()
        ->and(config('app.readererer_backup_time'))->toBe('18:05')
        ->and(config('backup.cleanup.default_strategy.keep_all_backups_for_days'))->toBe(14)
        ->and(config('backup.notifications.mail.to'))->toBe('backups@example.org');
});

test('backup settings reject invalid values', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), settings_payload(['backup_time' => '25:00', 'backup_keep_days' => '0', 'backup_email' => 'not an email']))
        ->assertSessionHasErrors(['backup_time', 'backup_keep_days', 'backup_email']);
});

test('backups need a password to be turned on, which is then kept when left empty', function () {
    $admin = make_user(UserRole::Admin);
    config(['backup.backup.password' => null]);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['backups' => '1']))->assertSessionHasErrors('backup_password');
    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['backups' => '1', 'backup_password' => 'too short']))->assertSessionHasErrors('backup_password');
    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['backups' => '1', 'backup_password' => 'correct horse battery']))->assertSessionHasNoErrors();

    reload_settings();
    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['backups' => '1']))->assertSessionHasNoErrors();
    reload_settings();

    expect(config('backup.backup.password'))->toBe('correct horse battery');
});

test('Google registration is limited to the guest and member roles on a domain of its own', function () {
    $admin = make_user(UserRole::Admin);

    foreach ([UserRole::Moderator, UserRole::Admin] as $role) {
        $this->actingAs($admin)
            ->put(route('settings.update'), settings_payload(['google_register_domain' => 'example.org', 'google_register_role' => (string) $role->value]))
            ->assertSessionHasErrors('google_register_role');
    }

    $this->actingAs($admin)
        ->put(route('settings.update'), settings_payload(['google_register_domain' => 'gmail.com', 'google_register_role' => (string) UserRole::Member->value]))
        ->assertSessionHasErrors(['google_register_domain' => __('Public email providers cannot be used, because anyone can have an address there. Use your organisation\'s own domain.')]);

    $this->actingAs($admin)->get(route('settings.edit'))->assertDontSee('value="'.UserRole::Admin->value.'" @selected', false);
});

function stored_setting(string $name): mixed
{
    return json_decode(DB::table('settings')->where('name', $name)->value('payload'), true);
}

function unchanged_settings_payload(array $overrides = []): array
{
    return array_merge([
        'name' => config('app.name'),
        'image_max_kilobytes' => config('app.readererer_image_max_kilobytes'),
        'depping' => config('app.readererer_depping') ? '1' : '0',
        'backup_time' => config('app.readererer_backup_time'),
        'reminder_hours' => '',
        'reminder_minutes' => '',
        'concert_reminders' => config('app.readererer_concert_reminders'),
        'after_reminders' => config('app.readererer_after_reminders'),
        'two_factor' => config('app.readererer_two_factor'),
        'shown_user_fields' => config('app.readererer_shown_user_fields'),
    ], $overrides);
}

test('saving the form as it was shown stores nothing, so the defaults keep applying', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), unchanged_settings_payload())
        ->assertSessionHasNoErrors();

    expect(stored_setting('name'))->toBeNull()
        ->and(stored_setting('image_max_kilobytes'))->toBeNull()
        ->and(stored_setting('depping'))->toBeNull()
        ->and(stored_setting('backup_time'))->toBeNull()
        ->and(stored_setting('reminder_minutes'))->toBeNull()
        ->and(stored_setting('concert_reminders'))->toBeNull()
        ->and(stored_setting('after_reminders'))->toBeNull()
        ->and(stored_setting('two_factor'))->toBeNull()
        ->and(stored_setting('shown_user_fields'))->toBeNull()
        ->and(stored_setting('google_client_id'))->toBeNull();
});

test('only the fields that were changed are stored', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('settings.update'), unchanged_settings_payload(['name' => 'Riverside Band', 'depping' => config('app.readererer_depping') ? '0' : '1']))
        ->assertSessionHasNoErrors();

    expect(stored_setting('name'))->toBe('Riverside Band')
        ->and(stored_setting('depping'))->toBe(! config('app.readererer_depping'))
        ->and(stored_setting('image_max_kilobytes'))->toBeNull()
        ->and(stored_setting('after_reminders'))->toBeNull();
});

test('a stored setting that is saved as shown keeps its value and one left out of the form is not touched', function () {
    $admin = make_user(UserRole::Admin);
    app(GeneralSettings::class)->fill(['name' => 'Riverside Band', 'van_drivers' => false])->save();
    reload_settings();

    $this->actingAs($admin)
        ->put(route('settings.update'), unchanged_settings_payload())
        ->assertSessionHasNoErrors();

    expect(stored_setting('name'))->toBe('Riverside Band')
        ->and(stored_setting('van_drivers'))->toBeFalse();
});

test('a stored setting shows a reset link and an unset one does not', function () {
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('settings.edit'))->assertDontSee(__('Reset to default'));

    app(GeneralSettings::class)->fill(['name' => 'Riverside Band'])->save();

    $this->actingAs($admin)->get(route('settings.edit'))
        ->assertSee(__('Reset to default'))
        ->assertSee('formaction="'.route('settings.reset', 'name').'"', false)
        ->assertDontSee('formaction="'.route('settings.reset', 'depping').'"', false);
});

test('resetting a setting returns it to its default', function () {
    app(GeneralSettings::class)->fill(['name' => 'Riverside Band', 'depping' => true])->save();
    Log::spy();

    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('settings.reset', 'name'))
        ->assertRedirect(route('settings.edit'));

    expect(stored_setting('name'))->toBeNull()
        ->and(stored_setting('depping'))->toBeTrue();
    Log::shouldHaveReceived('info')->with('Site setting reset', ['key' => 'name'])->once();
});

test('resetting the logo deletes the uploaded file', function () {
    $admin = make_user(UserRole::Admin);
    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['logo' => UploadedFile::fake()->image('logo.png')]));
    $path = stored_setting('logo');
    Storage::disk('public')->assertExists($path);

    $this->actingAs($admin)->delete(route('settings.reset', 'logo'));

    expect(stored_setting('logo'))->toBeNull();
    Storage::disk('public')->assertMissing($path);
});

test('only known settings can be reset', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->delete('/settings/not_a_setting')
        ->assertClientError();
});

test('settings without a field on the page cannot be reset', function (string $key) {
    app(GeneralSettings::class)->fill(['google_client_secret' => 'client-secret'])->save();

    $this->actingAs(make_user(UserRole::Admin))
        ->delete('/settings/'.$key)
        ->assertClientError();

    reload_settings();
    expect(config('services.google.client_secret'))->toBe('client-secret');
})->with(['feature_flags', 'membermojo_password', 'membermojo_cookies', 'membermojo_status', 'google_client_secret']);

test('only admins can reset a setting', function (UserRole $role) {
    app(GeneralSettings::class)->fill(['name' => 'Riverside Band'])->save();

    $this->actingAs(make_user($role))->delete(route('settings.reset', 'name'))->assertForbidden();

    expect(stored_setting('name'))->toBe('Riverside Band');
})->with([UserRole::Member, UserRole::Moderator]);

test('the Google client secret can be removed with its tick-box, but an empty field leaves it alone', function () {
    $admin = make_user(UserRole::Admin);
    $this->actingAs($admin)->get(route('settings.edit'))->assertDontSee('name="remove_google_client_secret"', false);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['google_client_secret' => 'client-secret']))->assertSessionHasNoErrors();
    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['google_client_secret' => '']))->assertSessionHasNoErrors();
    reload_settings();

    expect(config('services.google.client_secret'))->toBe('client-secret');
    $this->actingAs($admin)->get(route('settings.edit'))->assertSee('name="remove_google_client_secret"', false);

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['remove_google_client_secret' => '1']))->assertSessionHasNoErrors();

    expect(stored_setting('google_client_secret'))->toBeNull();
    $this->actingAs($admin)->get(route('settings.edit'))->assertDontSee('name="remove_google_client_secret"', false);
});

test('the Google client secret cannot be removed while Google login is on', function () {
    $admin = make_user(UserRole::Admin);
    $google = ['google_login' => '1', 'google_client_id' => 'client-id'];
    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['google_client_secret' => 'client-secret'] + $google))->assertSessionHasNoErrors();

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['remove_google_client_secret' => '1'] + $google))
        ->assertSessionHasErrors(['google_client_secret' => __('Google login needs a client secret. Enter one, or turn Google login off.')]);
    reload_settings();
    expect(config('services.google.client_secret'))->toBe('client-secret');

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['remove_google_client_secret' => '1', 'google_client_secret' => 'new-secret'] + $google))->assertSessionHasNoErrors();
    reload_settings();
    expect(config('services.google.client_secret'))->toBe('new-secret');

    $this->actingAs($admin)->put(route('settings.update'), settings_payload(['remove_google_client_secret' => '1', 'google_login' => '0']))->assertSessionHasNoErrors();
    expect(stored_setting('google_client_secret'))->toBeNull();
});

test('settings that are not migrated yet leave the config at its defaults', function () {
    Schema::drop('settings');
    app()->forgetInstance(GeneralSettings::class);

    GeneralSettings::applyToConfig();

    expect(GeneralSettings::applied())->toBeFalse();
});

test('settings are skipped while no database can be reached', function () {
    config([
        'database.connections.unreachable' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'none', 'username' => 'none', 'password' => ''],
        'database.default' => 'unreachable',
    ]);
    app()->forgetInstance(GeneralSettings::class);

    GeneralSettings::applyToConfig();
    config(['database.default' => 'sqlite']);

    expect(GeneralSettings::applied())->toBeFalse();
});

test('a failed settings load is not mistaken for settings that are not migrated yet', function () {
    DB::beforeExecuting(function (string $query) {
        if (str_contains($query, 'from "settings"')) {
            throw new QueryException('sqlite', $query, [], new PDOException('database is locked'));
        }
    });
    app()->forgetInstance(GeneralSettings::class);

    GeneralSettings::applyToConfig();
})->throws(QueryException::class);

test('settings that load are marked as loaded', function () {
    GeneralSettings::applyToConfig();

    expect(GeneralSettings::applied())->toBeTrue();
});

test('with RosterReminderTime on, the settings page sets the setup and van driver reminder time', function () {
    config(['app.readererer_feature_flags.'.RosterReminderTime::class => ['enabled' => true]]);
    Feature::flushCache();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->get(route('settings.edit'))->assertSee('name="roster_reminder_time"', false);

    $this->actingAs($admin)
        ->put(route('settings.update'), settings_payload(['roster_reminder_time' => '6:30pm']))
        ->assertSessionHasNoErrors();

    reload_settings();

    expect(config('app.readererer_roster_reminder_time'))->toBe('18:30');

    $this->actingAs($admin)
        ->put(route('settings.update'), settings_payload(['roster_reminder_time' => '']))
        ->assertSessionHasErrors('roster_reminder_time');
});

test('with RosterReminderTime off, the settings page has no setup and van driver reminder time', function () {
    $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))->assertDontSee('name="roster_reminder_time"', false);
});

test('with DelayedRosterEmails on, the settings page sets how long to wait before roster change emails', function () {
    config(['app.readererer_feature_flags.'.DelayedRosterEmails::class => ['enabled' => true]]);
    Feature::flushCache();
    $admin = make_user(UserRole::Admin);
    $save = fn (mixed $minutes) => $this->actingAs($admin)->put(route('settings.update'), settings_payload(['roster_email_wait_minutes' => $minutes]));

    $this->actingAs($admin)->get(route('settings.edit'))->assertSeeInOrder(['name="roster_email_wait_minutes"', 'value="15"'], false);

    $save(15)->assertSessionHasNoErrors();
    expect(app(GeneralSettings::class)->refresh()->roster_email_wait_minutes)->toBeNull();

    $save(0)->assertSessionHasNoErrors();
    reload_settings();
    expect(config('app.readererer_roster_email_wait_minutes'))->toBe(0);

    foreach (['', -1, 1441, 'soon'] as $refused) {
        $save($refused)->assertSessionHasErrors('roster_email_wait_minutes');
    }
});

test('the settings page has no wait before roster change emails while it does nothing', function (bool $flag, bool $features) {
    config([
        'app.readererer_feature_flags.'.DelayedRosterEmails::class => ['enabled' => $flag],
        'app.readererer_setup_groups' => $features,
        'app.readererer_van_drivers' => $features,
    ]);
    Feature::flushCache();

    $this->actingAs(make_user(UserRole::Admin))->get(route('settings.edit'))->assertDontSee('name="roster_email_wait_minutes"', false);
})->with(['flag off' => [false, true], 'no setup groups or van drivers' => [true, false]]);
