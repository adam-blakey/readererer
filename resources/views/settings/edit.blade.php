@props(['page_name', 'has_uploaded_logo', 'has_uploaded_logo_dark', 'has_uploaded_favicon', 'has_google_client_secret', 'latest_backup', 'checks', 'switch_groups'])

@php
	use App\Enums\Color;
	use App\Enums\UserRole;
	use App\Settings\GeneralSettings;

	$terminology = config('app.readererer_terminology');
	$social_links = config('app.readererer_social_links') ?? [];
	$user_fields = [
		'phone_number' => __('Phone number'),
		'address' => __('Address'),
		'emergency_contact' => __('Emergency contact details'),
		'date_of_birth' => __('Date of birth'),
		'has_photo_permission' => __('Photograph permission'),
		'is_gift_aiding_subs' => __('Gift aid subs'),
	];
	$shown_user_fields = old('shown_user_fields', config('app.readererer_shown_user_fields'));
	$sections = array_filter([
		['ensembles.index', 'music', __('Ensembles')],
		['instrumentfamilys.index', 'guitar-pick', __('Instrument families')],
		['terms.index', 'calendar-month', __('Terms')],
		['locations.index', 'map-pin', __('Locations')],
		['dresscodes.index', 'shirt', __('Dress codes')],
		config('app.readererer_setup_groups') ? ['setupgroups.index', 'users', __('Setup groups')] : null,
	]);
	$can_edit = Gate::allows('edit.settings');
	$failed = collect($checks)->reject(fn ($check) => $check[1])->count();
	$after_reminders = [
		'nothing' => __('Nothing'),
		'follow_up' => __('Email the admins about changes'),
		'lock' => __('Lock the poll for members'),
	];
	$concert_reminder_modes = [
		'same' => __('Same as rehearsals'),
		'off' => __('Off'),
		'custom' => __('Custom'),
	];
	$two_factor = [
		'off' => __('Optional'),
		'encourage' => __('Encourage'),
		'enforce' => __('Require'),
	];
@endphp

<x-layout>
	<div class="container-xl">
		@if ($checks && $failed)
			@include('settings.checks')
		@endif

		<div class="card mb-3">
			<div class="card-body btn-list">
				@foreach ($sections as [$route, $icon, $title])
					<a class="btn" href="{{ route($route) }}"><x-icon :name="$icon" /> {{ $title }}</a>
				@endforeach
			</div>
		</div>

		<form action="{{ route('settings.update') }}" class="card" enctype="multipart/form-data" method="POST">
			@csrf
			@method('PUT')

			<fieldset class="card-body" @disabled(! $can_edit)>
				<x-forms.error-summary />

				<div class="row g-5">
					<div class="col-xl-6">
						<h2 class="mb-3">{{ __('Site') }}</h2>
						<div class="mb-3">
							<label class="form-label required" for="name">{{ __('Site name') }}</label>
							<input class="form-control @error('name') is-invalid @enderror" id="name" name="name" required type="text" value="{{ old('name', config('app.name')) }}">
							<div class="form-hint">{{ __('Shown in page titles and as the sender of emails.') }}</div>
							<x-settings.reset setting="name" />
							@error('name')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="logo">{{ __('Logo') }}</label>
							<x-logo class="mb-2 d-block settings-logo-preview" />
							<input accept="image/jpeg,image/png,image/webp" class="form-control @error('logo') is-invalid @enderror" id="logo" name="logo" type="file">
							<div class="form-hint">{{ __('JPEG, PNG or WebP, up to :size MB.', ['size' => round(config('app.readererer_image_max_kilobytes') / 1024, 1)]) }}</div>
							@error('logo')
								<x-forms.input-error :messages="$message" />
							@enderror
							@if ($has_uploaded_logo)
								<label class="mt-2 form-check">
									<input class="form-check-input" name="remove_logo" type="checkbox" value="1" @checked(old('remove_logo'))>
									<span class="form-check-label">{{ __('Remove the uploaded logo') }}</span>
								</label>
							@endif
						</div>
						<div class="mb-3">
							<label class="form-label" for="logo_dark">{{ __('Logo (dark theme)') }}</label>
							@if (($logo_dark_url = logo_dark_url()) !== null)
								<div class="mb-2 p-2 bg-dark rounded d-inline-block">
									<img alt="{{ config('app.name') }}" class="d-block settings-logo-preview" src="{{ $logo_dark_url }}">
								</div>
							@endif
							<input accept="image/jpeg,image/png,image/webp" class="form-control @error('logo_dark') is-invalid @enderror" id="logo_dark" name="logo_dark" type="file">
							<div class="form-hint">{{ __('Shown instead of the logo in the dark theme. Leave empty to use the logo in both themes.') }}</div>
							@error('logo_dark')
								<x-forms.input-error :messages="$message" />
							@enderror
							@if ($has_uploaded_logo_dark)
								<label class="mt-2 form-check">
									<input class="form-check-input" name="remove_logo_dark" type="checkbox" value="1" @checked(old('remove_logo_dark'))>
									<span class="form-check-label">{{ __('Remove the uploaded dark theme logo') }}</span>
								</label>
							@endif
						</div>
						<div class="mb-3">
							<label class="form-label" for="favicon">{{ __('Favicon') }}</label>
							<img alt="" class="mb-2 d-block settings-favicon-preview" src="{{ favicon_url() }}">
							<input accept="image/jpeg,image/png,image/webp" class="form-control @error('favicon') is-invalid @enderror" id="favicon" name="favicon" type="file">
							<div class="form-hint">{{ __('Shown in browser tabs. A square PNG works best.') }}</div>
							@error('favicon')
								<x-forms.input-error :messages="$message" />
							@enderror
							@if ($has_uploaded_favicon)
								<label class="mt-2 form-check">
									<input class="form-check-input" name="remove_favicon" type="checkbox" value="1" @checked(old('remove_favicon'))>
									<span class="form-check-label">{{ __('Remove the uploaded favicon') }}</span>
								</label>
							@endif
						</div>
						<div class="mb-3">
							<div class="form-label" id="primary_color_label">{{ __('Featured colour') }}</div>
							<div aria-labelledby="primary_color_label" class="row g-2" role="radiogroup">
								@foreach (Color::cases() as $color)
									<div class="col-auto">
										<label class="form-colorinput" title="{{ $color->label() }}">
											<input aria-label="{{ $color->label() }}" class="form-colorinput-input" name="primary_color" type="radio" value="{{ $color->value }}" @checked(old('primary_color', config('app.readererer_primary_color')) === $color->value)>
											<span class="form-colorinput-color bg-{{ $color->cssClass() }}"></span>
										</label>
									</div>
								@endforeach
							</div>
							<div class="form-hint">{{ __('Used for buttons, links and illustrations.') }}</div>
							<x-settings.reset setting="primary_color" />
							@error('primary_color')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label required" for="image_max_kilobytes">{{ __('Largest image upload (KB)') }}</label>
							<input class="form-control @error('image_max_kilobytes') is-invalid @enderror" id="image_max_kilobytes" max="10240" min="1" name="image_max_kilobytes" required type="number" value="{{ old('image_max_kilobytes', config('app.readererer_image_max_kilobytes')) }}">
							<x-settings.reset setting="image_max_kilobytes" />
							@error('image_max_kilobytes')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>

						@foreach ($switch_groups as $heading => $switches)
							<h2 class="mt-4 mb-3">{{ $heading }}</h2>
							@foreach ($switches as $key => [$label, $hint])
								<div class="mb-3">
									<input name="{{ $key }}" type="hidden" value="0">
									<label class="form-check form-switch">
										<input @class(['form-check-input', 'is-invalid' => $errors->has($key)]) id="{{ $key }}" name="{{ $key }}" type="checkbox" value="1" @checked(old($key, config('app.readererer_'.$key)))>
										<span class="form-check-label">{{ $label }}</span>
									</label>
									<div class="form-hint">{{ $hint }}</div>
									<x-settings.reset :setting="$key" />
									@error($key)
										<x-forms.input-error :messages="$message" />
									@enderror
								</div>
							@endforeach
						@endforeach

						<h2 class="mt-4 mb-3">{{ __('Reminders') }}</h2>
						@php($concert_reminders = old('concert_reminders', config('app.readererer_concert_reminders')))
						@php($roster_reminder_time = (config('app.readererer_setup_groups') || config('app.readererer_van_drivers')) && \Laravel\Pennant\Feature::active(\App\Features\RosterReminderTime::class))
						@foreach (['reminder' => [__('Time before a date to send reminders'), $roster_reminder_time ? __('Sends the attendance list to the ensemble admins this long before each date. Leave empty or enter 0 to send reminders only by hand.') : __('Sends the attendance list to the ensemble admins, and the setup and van driver reminders, this long before each date. Leave empty or enter 0 to send them only by hand.')], 'concert_reminder' => [__('Time before a concert to send reminders'), __('Sends the same reminders for concerts this long before each one.')]] as $key => [$label, $hint])
							@if ($key === 'concert_reminder')
								<div class="mb-3">
									<label class="form-label required" for="concert_reminders">{{ __('Reminders for concerts') }}</label>
									<select class="form-select @error('concert_reminders') is-invalid @enderror" id="concert_reminders" name="concert_reminders" required>
										@foreach ($concert_reminder_modes as $value => $label_text)
											<option value="{{ $value }}" @selected($concert_reminders === $value)>{{ $label_text }}</option>
										@endforeach
									</select>
									<div class="form-hint">{{ __('Concerts can be reminded at the same time as rehearsals, not at all, or at a time of their own.') }}</div>
									<x-settings.reset setting="concert_reminders" />
									@error('concert_reminders')
										<x-forms.input-error :messages="$message" />
									@enderror
								</div>
							@endif
							@php($minutes = (int) config('app.readererer_'.$key.'_minutes'))
							<div class="mb-3" @if ($key === 'concert_reminder') data-show-when="concert_reminders" data-show-values="custom" @if ($concert_reminders !== 'custom') hidden @endif @endif>
								<label class="form-label" for="{{ $key }}_hours">{{ $label }}</label>
								<div class="input-group">
									<input class="form-control @error($key.'_hours') is-invalid @enderror" id="{{ $key }}_hours" max="720" min="0" name="{{ $key }}_hours" type="number" value="{{ old($key.'_hours', intdiv($minutes, 60) ?: '') }}">
									<span class="input-group-text">{{ __('hours') }}</span>
									<input aria-label="{{ __('Minutes') }}" class="form-control @error($key.'_minutes') is-invalid @enderror" max="59" min="0" name="{{ $key }}_minutes" type="number" value="{{ old($key.'_minutes', $minutes % 60 ?: '') }}">
									<span class="input-group-text">{{ __('minutes') }}</span>
								</div>
								<div class="form-hint">{{ $hint }}</div>
								<x-settings.reset :setting="$key.'_minutes'" />
								@foreach (['_hours', '_minutes'] as $suffix)
									@error($key.$suffix)
										<x-forms.input-error :messages="$message" />
									@enderror
								@endforeach
							</div>
						@endforeach
						@if ($roster_reminder_time)
							<div class="mb-3">
								<label class="form-label required" for="roster_reminder_time">{{ __('Setup and van driver reminder time') }}</label>
								<x-forms.time-input id="roster_reminder_time" :invalid="$errors->has('roster_reminder_time')" name="roster_reminder_time" required :value="old('roster_reminder_time', config('app.readererer_roster_reminder_time'))" />
								<div class="form-hint">{{ __('Sends the setup and van driver reminders at this time the day before each date, while reminders are on for it.') }}</div>
								<x-settings.reset setting="roster_reminder_time" />
								@error('roster_reminder_time')
									<x-forms.input-error :messages="$message" />
								@enderror
							</div>
						@endif
						@if ((config('app.readererer_setup_groups') || config('app.readererer_van_drivers')) && \Laravel\Pennant\Feature::active(\App\Features\DelayedRosterEmails::class))
							<div class="mb-3">
								<label class="form-label required" for="roster_email_wait_minutes">{{ __('Wait before roster change emails (minutes)') }}</label>
								<input class="form-control @error('roster_email_wait_minutes') is-invalid @enderror" id="roster_email_wait_minutes" max="1440" min="0" name="roster_email_wait_minutes" required type="number" value="{{ old('roster_email_wait_minutes', config('app.readererer_roster_email_wait_minutes')) }}">
								<div class="form-hint">{{ __('Emails the people affected once the setup groups and van drivers have not changed for this long, so a mistake can be corrected first. Enter 0 to email them within a minute. It does not wait when a changed date starts within an hour.') }}</div>
								<x-settings.reset setting="roster_email_wait_minutes" />
								@error('roster_email_wait_minutes')
									<x-forms.input-error :messages="$message" />
								@enderror
							</div>
						@endif
						<div class="mb-3">
							<label class="form-label required" for="after_reminders">{{ __('After reminders are sent') }}</label>
							@php($has_reminder_time = collect($concert_reminders === 'custom' ? ['reminder', 'concert_reminder'] : ['reminder'])->contains(fn ($key) => (int) old($key.'_hours', 0) + (int) old($key.'_minutes', old() ? 0 : config('app.readererer_'.$key.'_minutes')) > 0))
							<select aria-describedby="poll-lock-hint" class="form-select @error('after_reminders') is-invalid @enderror" id="after_reminders" name="after_reminders" required>
								@foreach ($after_reminders as $value => $label)
									<option value="{{ $value }}" @selected(old('after_reminders', config('app.readererer_after_reminders')) === $value) @disabled($value === 'lock' && ! $has_reminder_time)>{{ $label }}</option>
								@endforeach
							</select>
							<div class="form-hint">{{ __('What happens when a reply changes after the reminder time. Moderators and admins can always change replies.') }}</div>
							<div class="form-hint text-warning" id="poll-lock-hint" @if ($has_reminder_time) hidden @endif>{{ __('"Lock the poll for members" needs a reminder time, because the poll locks when reminders go out. Enter one above first.') }}</div>
							<x-settings.reset setting="after_reminders" />
							@error('after_reminders')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>

						<h2 class="mt-4 mb-1" id="member-details">{{ __('Member details') }}</h2>
						<p class="text-secondary">{{ __('Ticked details are shown on member pages and forms. Unticking one hides it but keeps the details already saved.') }}</p>
						@foreach ($user_fields as $key => $label)
							<label class="form-check">
								<input class="form-check-input" name="shown_user_fields[]" type="checkbox" value="{{ $key }}" @checked(in_array($key, $shown_user_fields))>
								<span class="form-check-label">{{ $label }}</span>
							</label>
						@endforeach
						<x-settings.reset setting="shown_user_fields" />
					</div>
					<div class="col-xl-6">
						<h2 class="mb-1" id="wording">{{ __('Wording') }}</h2>
						<p class="text-secondary">{{ __('Replace these words throughout the site. Leave a box empty to keep the original word, and use lower case unless the word is always capitalised.') }}</p>
						<div class="table-responsive">
							<table class="table table-vcenter">
								<thead>
									<tr>
										<th>{{ __('Word') }}</th>
										<th>{{ __('Singular') }}</th>
										<th>{{ __('Plural') }}</th>
									</tr>
								</thead>
								<tbody>
									@foreach (GeneralSettings::TERMS as $singular => $plural)
										<tr>
											<td>{{ $singular }} / {{ $plural }}</td>
											@foreach ([$singular, $plural] as $word)
												<td>
													<input aria-label="{{ $word }}" class="form-control @error('terminology.'.$word) is-invalid @enderror" maxlength="50" name="terminology[{{ $word }}]" placeholder="{{ $word }}" type="text" value="{{ old('terminology.'.$word, $terminology[$word] ?? '') }}">
													@error('terminology.'.$word)
														<x-forms.input-error :messages="$message" />
													@enderror
												</td>
											@endforeach
										</tr>
									@endforeach
								</tbody>
							</table>
						</div>
						<x-settings.reset setting="terminology" />

						<h2 class="mt-4 mb-1" id="social-links">{{ __('Social links') }}</h2>
						<p class="text-secondary">{{ __('Shown as icons at the bottom of every email. Leave a box empty to leave that icon out.') }}</p>
						@foreach (GeneralSettings::SOCIAL_NETWORKS as $network => [$label])
							<div class="mb-3">
								<label class="form-label" for="social_links_{{ $network }}">{{ $label }}</label>
								<input class="form-control @error('social_links.'.$network) is-invalid @enderror" id="social_links_{{ $network }}" maxlength="255" name="social_links[{{ $network }}]" placeholder="https://" type="url" value="{{ old('social_links.'.$network, $social_links[$network] ?? '') }}">
								@error('social_links.'.$network)
									<x-forms.input-error :messages="$message" />
								@enderror
							</div>
						@endforeach
						<x-settings.reset setting="social_links" />

						<h2 class="mt-4 mb-3">{{ __('Two-factor authentication') }}</h2>
						<div class="mb-3">
							<label class="form-label required" for="two_factor">{{ __('Two-factor authentication for members') }}</label>
							<select class="form-select @error('two_factor') is-invalid @enderror" id="two_factor" name="two_factor" required>
								@foreach ($two_factor as $value => $label)
									<option value="{{ $value }}" @selected(old('two_factor', config('app.readererer_two_factor')) === $value)>{{ $label }}</option>
								@endforeach
							</select>
							<div class="form-hint">{{ __('Encourage shows a notice on the dashboard to everyone who has not turned it on. Require sends them to set it up before they can do anything else. Shared ensemble logins are never asked.') }}</div>
							<x-settings.reset setting="two_factor" />
							@error('two_factor')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>

						<h2 class="mt-4 mb-1" id="google-login">{{ __('Login with Google') }}</h2>
						<p class="text-secondary">{!! __('Lets members log in with the Google account that has their email address. :create of type Web application in the Google Cloud console and add :url as an authorised redirect URI. To change a client you already have, open it from the :clients.', [
							'create' => '<a href="https://console.cloud.google.com/auth/clients/create" rel="noopener" target="_blank">'.e(__('Create an OAuth client')).'</a>',
							'url' => '<code>'.e(route('google.callback')).'</code>',
							'clients' => '<a href="https://console.cloud.google.com/auth/clients" rel="noopener" target="_blank">'.e(__('Clients page')).'</a>',
						]) !!}</p>
						<div class="mb-3">
							<input name="google_login" type="hidden" value="0">
							<label class="form-check form-switch">
								<input @class(['form-check-input', 'is-invalid' => $errors->has('google_login')]) name="google_login" type="checkbox" value="1" @checked(old('google_login', config('app.readererer_google_login')))>
								<span class="form-check-label">{{ __('Allow login with Google') }}</span>
							</label>
							<x-settings.reset setting="google_login" />
						</div>
						<div class="mb-3">
							<label class="form-label" for="google_client_id">{{ __('Client ID') }}</label>
							<input class="form-control @error('google_client_id') is-invalid @enderror" id="google_client_id" maxlength="255" name="google_client_id" type="text" value="{{ old('google_client_id', config('services.google.client_id')) }}">
							<x-settings.reset setting="google_client_id" />
							@error('google_client_id')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="google_client_secret">{{ __('Client secret') }}</label>
							<input autocomplete="new-password" class="form-control @error('google_client_secret') is-invalid @enderror" id="google_client_secret" maxlength="255" name="google_client_secret" type="password">
							<div class="form-hint">{{ $has_google_client_secret ? __('A secret is saved. Leave this empty to keep it.') : __('Stored encrypted.') }}</div>
							@if (filled(app(GeneralSettings::class)->google_client_secret))
								<label class="mt-2 form-check">
									<input class="form-check-input" name="remove_google_client_secret" type="checkbox" value="1" @checked(old('remove_google_client_secret'))>
									<span class="form-check-label">{{ __('Remove the saved secret') }}</span>
								</label>
							@endif
							@error('google_client_secret')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="google_register_domain">{{ __('Register new users from this domain') }}</label>
							<div class="input-group">
								<span class="input-group-text">@</span>
								<input class="form-control @error('google_register_domain') is-invalid @enderror" id="google_register_domain" maxlength="255" name="google_register_domain" placeholder="example.org" type="text" value="{{ old('google_register_domain', config('app.readererer_google_register_domain')) }}">
							</div>
							<div class="form-hint">{{ __('Someone logging in with a Google Workspace account on this domain who has no account yet gets one with the role below. Leave empty to only let existing users log in.') }}</div>
							<x-settings.reset setting="google_register_domain" />
							@error('google_register_domain')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="google_register_role">{{ __('Role for new users') }}</label>
							<select class="form-select @error('google_register_role') is-invalid @enderror" id="google_register_role" name="google_register_role">
								<option value="">{{ __('None') }}</option>
								@foreach (UserRole::cases() as $role)
									@continue(! in_array($role, UserRole::GOOGLE_REGISTRATION_ROLES, true))
									<option value="{{ $role->value }}" @selected((string) old('google_register_role', config('app.readererer_google_register_role')) === (string) $role->value)>{{ $role->label() }}</option>
								@endforeach
							</select>
							<x-settings.reset setting="google_register_role" />
							@error('google_register_role')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>

						<h2 class="mt-4 mb-1" id="backups">{{ __('Backups') }}</h2>
						<p class="text-secondary">
							{{ __('Saves an encrypted zip of the database, uploaded images and copies of sent emails every day.') }}
							@if ($latest_backup)
								{{ __('Latest backup: :date (:size).', ['date' => $latest_backup->date()->format('j M Y '.time_format()), 'size' => Illuminate\Support\Number::fileSize($latest_backup->sizeInBytes())]) }}
							@else
								{{ __('No backups yet.') }}
							@endif
						</p>
						<div class="mb-3">
							<input name="backups" type="hidden" value="0">
							<label class="form-check form-switch">
								<input @class(['form-check-input', 'is-invalid' => $errors->has('backups')]) name="backups" type="checkbox" value="1" @checked(old('backups', config('app.readererer_backups')))>
								<span class="form-check-label">{{ __('Back up the site every day') }}</span>
							</label>
							<x-settings.reset setting="backups" />
						</div>
						<div class="mb-3">
							<label class="form-label" for="backup_time">{{ __('Backup time') }}</label>
							<x-forms.time-input id="backup_time" :invalid="$errors->has('backup_time')" name="backup_time" :value="old('backup_time', config('app.readererer_backup_time'))" />
							<x-settings.reset setting="backup_time" />
							@error('backup_time')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="backup_keep_days">{{ __('Keep backups for (days)') }}</label>
							<input class="form-control @error('backup_keep_days') is-invalid @enderror" id="backup_keep_days" max="3650" min="1" name="backup_keep_days" type="number" value="{{ old('backup_keep_days', config('backup.cleanup.default_strategy.keep_all_backups_for_days')) }}">
							<div class="form-hint">{{ __('Older backups are deleted after each new one, but the newest is always kept.') }}</div>
							<x-settings.reset setting="backup_keep_days" />
							@error('backup_keep_days')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="backup_email">{{ __('Email failed backups to') }}</label>
							<input class="form-control @error('backup_email') is-invalid @enderror" id="backup_email" maxlength="255" name="backup_email" type="email" value="{{ old('backup_email', implode(',', (array) config('backup.notifications.mail.to'))) }}">
							<div class="form-hint">{{ __('Leave empty to send no emails.') }}</div>
							<x-settings.reset setting="backup_email" />
							@error('backup_email')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label @class(['form-label', 'required' => blank(config('backup.backup.password'))]) for="backup_password">{{ __('Backup password') }}</label>
							<input autocomplete="new-password" class="form-control @error('backup_password') is-invalid @enderror" id="backup_password" maxlength="255" minlength="12" name="backup_password" type="password">
							<div class="form-hint">{{ filled(config('backup.backup.password')) ? __('A password is saved. Leave this empty to keep it.') : __('Backups are zipped with AES-256 using this password. Keep a copy somewhere safe, as a backup cannot be opened without it.') }}</div>
							<x-settings.reset setting="backup_password" />
							@error('backup_password')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
					</div>
				</div>
			</fieldset>
			@if ($can_edit)
				<div class="card-footer d-flex justify-content-between align-items-start gap-3">
					<div class="btn-list">
						<a class="btn" href="{{ route('settings.import') }}">{{ __('Import from Pollererer') }}</a>
						<a class="btn" href="{{ route('settings.membermojo') }}">{{ __('Import from Membermojo') }}</a>
						<a class="btn" href="{{ route('settings.monitoring') }}">{{ __('Monitoring') }}</a>
						<a class="btn" href="{{ route('settings.test-reminder.create') }}">{{ __('Test reminder') }}</a>
					</div>
					<button class="btn btn-primary text-wrap" type="submit">{{ __('Save settings') }}</button>
				</div>
			@endif
		</form>
		@if ($can_edit)
			<form id="settings-reset" method="POST">
				@csrf
				@method('DELETE')
			</form>
		@endif

		@if ($checks && ! $failed)
			<div class="mt-3">
				@include('settings.checks')
			</div>
		@endif
	</div>
</x-layout>
