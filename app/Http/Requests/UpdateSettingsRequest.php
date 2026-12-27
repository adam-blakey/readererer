<?php

namespace App\Http\Requests;

use App\Enums\Color;
use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSettingsRequest extends FormRequest
{
    private const array PUBLIC_EMAIL_DOMAINS = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'hotmail.co.uk', 'live.com', 'live.co.uk', 'msn.com',
        'yahoo.com', 'yahoo.co.uk', 'ymail.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com', 'proton.me', 'protonmail.com',
        'gmx.com', 'gmx.co.uk', 'mail.com', 'btinternet.com', 'sky.com', 'virginmedia.com', 'talktalk.net',
    ];

    public function authorize(): bool
    {
        return $this->user()->can('edit.settings');
    }

    public function rules(): array
    {
        $words = array_merge(array_keys(GeneralSettings::TERMS), array_values(GeneralSettings::TERMS));

        return [
            'name' => ['required', 'string', 'max:255'],
            'logo' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:'.config('app.readererer_image_max_kilobytes')],
            'remove_logo' => ['sometimes', 'boolean'],
            'logo_dark' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:'.config('app.readererer_image_max_kilobytes')],
            'remove_logo_dark' => ['sometimes', 'boolean'],
            'favicon' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:'.config('app.readererer_image_max_kilobytes')],
            'remove_favicon' => ['sometimes', 'boolean'],
            'primary_color' => ['nullable', Rule::enum(Color::class)],
            'assume_attending' => ['sometimes', 'boolean'],
            'allow_change_to_unknown' => ['sometimes', 'boolean'],
            'repeating_headings' => ['sometimes', 'boolean'],
            'depping' => ['sometimes', 'boolean'],
            'hide_past_dates' => ['sometimes', 'boolean'],
            'setup_groups' => ['sometimes', 'boolean'],
            'van_drivers' => ['sometimes', 'boolean'],
            'single_ensemble' => ['sometimes', 'boolean', Rule::when(Ensemble::count() > 1, 'declined')],
            'log_emails' => ['sometimes', 'boolean'],
            'analytics' => ['sometimes', 'boolean'],
            'abbreviate_surnames' => ['sometimes', 'boolean'],
            'email_previews' => ['sometimes', 'boolean'],
            'twenty_four_hour_clock' => ['sometimes', 'boolean'],
            'backups' => ['sometimes', 'boolean'],
            'backup_time' => ['nullable', 'date_format:H:i'],
            'backup_keep_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'backup_email' => ['nullable', 'email:filter', 'max:255'],
            'backup_password' => ['nullable', 'string', 'min:12', 'max:255', Rule::requiredIf(fn () => $this->boolean('backups') && blank(config('backup.backup.password')))],
            'reminder_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'reminder_minutes' => ['nullable', 'integer', 'min:0', 'max:59'],
            'concert_reminders' => ['required', Rule::in(GeneralSettings::CONCERT_REMINDERS)],
            'concert_reminder_hours' => ['nullable', 'integer', 'min:0', 'max:720'],
            'concert_reminder_minutes' => ['nullable', 'integer', 'min:0', 'max:59'],
            'roster_reminder_time' => ['sometimes', 'required', 'date_format:H:i'],
            'roster_email_wait_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:1440'],
            'after_reminders' => ['required', Rule::in(GeneralSettings::AFTER_REMINDERS), Rule::when(! $this->hasReminderTime(), 'not_in:lock')],
            'two_factor' => ['required', Rule::in(GeneralSettings::TWO_FACTOR)],
            'image_max_kilobytes' => ['required', 'integer', 'min:1', 'max:10240'],
            'terminology' => ['sometimes', 'array:'.implode(',', $words)],
            'terminology.*' => ['nullable', 'string', 'max:50'],
            'social_links' => ['sometimes', 'array:'.implode(',', array_keys(GeneralSettings::SOCIAL_NETWORKS))],
            'social_links.*' => ['nullable', 'string', 'max:255', 'url:https'],
            'shown_user_fields' => ['sometimes', 'array'],
            'shown_user_fields.*' => [Rule::in(array_keys(User::OPTIONAL_FIELDS))],
            'google_login' => ['sometimes', 'boolean'],
            'google_client_id' => ['nullable', 'string', 'max:255', 'required_if_accepted:google_login'],
            'google_client_secret' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn () => $this->boolean('google_login') && (blank(app(GeneralSettings::class)->google_client_secret) || $this->boolean('remove_google_client_secret')))],
            'remove_google_client_secret' => ['sometimes', 'boolean'],
            'google_register_domain' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9-]+(\.[a-z0-9-]+)+$/i', Rule::notIn(self::PUBLIC_EMAIL_DOMAINS), 'required_with:google_register_role'],
            'google_register_role' => ['nullable', Rule::enum(UserRole::class)->only(UserRole::GOOGLE_REGISTRATION_ROLES), 'required_with:google_register_domain'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->input('concert_reminders') === 'custom' && (int) $this->input('concert_reminder_hours') * 60 + (int) $this->input('concert_reminder_minutes') < 1) {
                $validator->errors()->add('concert_reminder_hours', __('Enter how long before a concert to send reminders.'));
            }
        }];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['backup_time' => normalise_time($this->input('backup_time'))]);

        if ($this->has('roster_reminder_time')) {
            $this->merge(['roster_reminder_time' => normalise_time($this->input('roster_reminder_time'))]);
        }
    }

    public function messages(): array
    {
        return [
            'google_register_domain.not_in' => __('Public email providers cannot be used, because anyone can have an address there. Use your organisation\'s own domain.'),
            'google_register_domain.regex' => __('Enter a domain name such as example.org, without the @.'),
            'google_client_secret.required' => __('Google login needs a client secret. Enter one, or turn Google login off.'),
            'after_reminders.not_in' => __('"Lock the poll for members" needs a reminder time, because the poll locks when reminders go out. Enter one above first.'),
            'after_reminders.required' => __('Choose what happens after reminders are sent. The poll can only be locked once a reminder time is entered.'),
            'single_ensemble.declined' => __('Single-ensemble mode needs a site with at most one ensemble.'),
        ];
    }

    private function hasReminderTime(): bool
    {
        $keys = $this->input('concert_reminders') === 'custom' ? ['reminder', 'concert_reminder'] : ['reminder'];

        return collect($keys)->contains(fn (string $key) => (int) $this->input($key.'_hours') > 0 || (int) $this->input($key.'_minutes') > 0);
    }
}
