@props(['page_name', 'has_uploaded_logo', 'has_uploaded_favicon', 'has_google_client_secret', 'latest_backup', 'checks'])

@php
	use App\Enums\Color;
	use App\Enums\UserRole;
	use App\Settings\GeneralSettings;

	$terminology = config('app.readererer_terminology');
	$social_links = config('app.readererer_social_links') ?? [];
	$switch_groups = [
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
		'follow_up' => __('Email the admins about each change'),
		'lock' => __('Lock the poll for members'),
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
				<x-forms.error-summary :fields="['name', 'logo', 'remove_logo', 'favicon', 'remove_favicon', 'primary_color', 'image_max_kilobytes', 'assume_attending', 'allow_change_to_unknown', 'repeating_headings', 'hide_past_dates', 'depping', 'setup_groups', 'van_drivers', 'single_ensemble', 'reminder_hours', 'reminder_minutes', 'concert_reminder_hours', 'concert_reminder_minutes', 'after_reminders', 'log_emails', 'email_previews', 'analytics', 'abbreviate_surnames', 'twenty_four_hour_clock', 'terminology', 'terminology.*', 'social_links', 'social_links.*', 'shown_user_fields', 'shown_user_fields.*', 'google_login', 'google_client_id', 'google_client_secret', 'google_register_domain', 'google_register_role', 'backups', 'backup_time', 'backup_keep_days', 'backup_email']" />
				@if (session('status'))
					<div class="alert alert-success" role="alert">{{ session('status') }}</div>
				@endif

				<div class="row g-5">
					<div class="col-xl-6">
						<h2 class="mb-3">{{ __('Site') }}</h2>
						<div class="mb-3">
							<label class="form-label required" for="name">{{ __('Site name') }}</label>
							<input class="form-control @error('name') is-invalid @enderror" id="name" name="name" required type="text" value="{{ old('name', config('app.name')) }}">
							<div class="form-hint">{{ __('Shown in page titles and as the sender of emails.') }}</div>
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
							@error('primary_color')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label required" for="image_max_kilobytes">{{ __('Largest image upload (KB)') }}</label>
							<input class="form-control @error('image_max_kilobytes') is-invalid @enderror" id="image_max_kilobytes" max="10240" min="1" name="image_max_kilobytes" required type="number" value="{{ old('image_max_kilobytes', config('app.readererer_image_max_kilobytes')) }}">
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
										<input @class(['form-check-input', 'is-invalid' => $errors->has($key)]) name="{{ $key }}" type="checkbox" value="1" @checked(old($key, config('app.readererer_'.$key)))>
										<span class="form-check-label">{{ $label }}</span>
									</label>
									<div class="form-hint">{{ $hint }}</div>
									@error($key)
										<x-forms.input-error :messages="$message" />
									@enderror
								</div>
							@endforeach
						@endforeach

						<h2 class="mt-4 mb-3">{{ __('Reminders') }}</h2>
						@foreach (['reminder' => [__('Time before a date to send reminders'), __('Sends the attendance list to the ensemble admins, and the setup and van driver reminders, this long before each date. Leave empty to send them only by hand.')], 'concert_reminder' => [__('Time before a concert to send reminders'), __('Concerts use this instead when it is set. Leave empty to use the same time as rehearsals.')]] as $key => [$label, $hint])
							@php($minutes = (int) config('app.readererer_'.$key.'_minutes'))
							<div class="mb-3">
								<label class="form-label" for="{{ $key }}_hours">{{ $label }}</label>
								<div class="input-group">
									<input class="form-control @error($key.'_hours') is-invalid @enderror" id="{{ $key }}_hours" max="720" min="0" name="{{ $key }}_hours" type="number" value="{{ old($key.'_hours', intdiv($minutes, 60) ?: '') }}">
									<span class="input-group-text">{{ __('hours') }}</span>
									<input aria-label="{{ __('Minutes') }}" class="form-control @error($key.'_minutes') is-invalid @enderror" max="59" min="0" name="{{ $key }}_minutes" type="number" value="{{ old($key.'_minutes', $minutes % 60 ?: '') }}">
									<span class="input-group-text">{{ __('minutes') }}</span>
								</div>
								<div class="form-hint">{{ $hint }}</div>
								@foreach (['_hours', '_minutes'] as $suffix)
									@error($key.$suffix)
										<x-forms.input-error :messages="$message" />
									@enderror
								@endforeach
							</div>
						@endforeach
						<div class="mb-3">
							<label class="form-label required" for="after_reminders">{{ __('After reminders are sent') }}</label>
							<select class="form-select @error('after_reminders') is-invalid @enderror" id="after_reminders" name="after_reminders" required>
								@foreach ($after_reminders as $value => $label)
									<option value="{{ $value }}" @selected(old('after_reminders', config('app.readererer_after_reminders')) === $value)>{{ $label }}</option>
								@endforeach
							</select>
							<div class="form-hint">{{ __('What happens when a reply changes after the reminder time. Moderators and admins can always change replies.') }}</div>
							@error('after_reminders')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>

						<h2 class="mt-4 mb-1">{{ __('Member details') }}</h2>
						<p class="text-secondary">{{ __('Ticked details are shown on member pages and forms. Unticking one hides it but keeps the details already saved.') }}</p>
						@foreach ($user_fields as $key => $label)
							<label class="form-check">
								<input class="form-check-input" name="shown_user_fields[]" type="checkbox" value="{{ $key }}" @checked(in_array($key, $shown_user_fields))>
								<span class="form-check-label">{{ $label }}</span>
							</label>
						@endforeach
					</div>
					<div class="col-xl-6">
						<h2 class="mb-1">{{ __('Wording') }}</h2>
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

						<h2 class="mt-4 mb-1">{{ __('Social links') }}</h2>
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

						<h2 class="mt-4 mb-1">{{ __('Login with Google') }}</h2>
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
						</div>
						<div class="mb-3">
							<label class="form-label" for="google_client_id">{{ __('Client ID') }}</label>
							<input class="form-control @error('google_client_id') is-invalid @enderror" id="google_client_id" maxlength="255" name="google_client_id" type="text" value="{{ old('google_client_id', config('services.google.client_id')) }}">
							@error('google_client_id')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="google_client_secret">{{ __('Client secret') }}</label>
							<input autocomplete="new-password" class="form-control @error('google_client_secret') is-invalid @enderror" id="google_client_secret" maxlength="255" name="google_client_secret" type="password">
							<div class="form-hint">{{ $has_google_client_secret ? __('A secret is saved. Leave this empty to keep it.') : __('Stored encrypted.') }}</div>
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
							@error('google_register_role')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>

						<h2 class="mt-4 mb-1">{{ __('Backups') }}</h2>
						<p class="text-secondary">
							{{ __('Saves a zip of the database and uploaded images every day.') }}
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
						</div>
						<div class="mb-3">
							<label class="form-label" for="backup_time">{{ __('Backup time') }}</label>
							<x-forms.time-input id="backup_time" :invalid="$errors->has('backup_time')" name="backup_time" :value="old('backup_time', config('app.readererer_backup_time'))" />
							@error('backup_time')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="backup_keep_days">{{ __('Keep backups for (days)') }}</label>
							<input class="form-control @error('backup_keep_days') is-invalid @enderror" id="backup_keep_days" max="3650" min="1" name="backup_keep_days" type="number" value="{{ old('backup_keep_days', config('backup.cleanup.default_strategy.keep_all_backups_for_days')) }}">
							<div class="form-hint">{{ __('Older backups are deleted after each new one, but the newest is always kept.') }}</div>
							@error('backup_keep_days')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div class="mb-3">
							<label class="form-label" for="backup_email">{{ __('Email failed backups to') }}</label>
							<input class="form-control @error('backup_email') is-invalid @enderror" id="backup_email" maxlength="255" name="backup_email" type="email" value="{{ old('backup_email', implode(',', (array) config('backup.notifications.mail.to'))) }}">
							<div class="form-hint">{{ __('Leave empty to send no emails.') }}</div>
							@error('backup_email')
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
					</div>
					<button class="btn btn-primary text-wrap" type="submit">{{ __('Save settings') }}</button>
				</div>
			@endif
		</form>

		@if ($can_edit)
			@feature(\App\Features\TestReminders::class)
				<form action="{{ route('settings.test-reminder') }}" class="card mt-3" method="POST">
					@csrf
					<div class="card-body">
						<x-forms.error-summary :fields="['test_reminder_at', 'test_reminder_email']" />
						<h2 class="mb-1">{{ __('Test reminder') }}</h2>
						<p class="text-secondary">{{ __('Sends a test email from the scheduled reminders command at the time you choose, to check that the scheduler is running and emails are sent.') }}</p>
						@php($format = fn ($time) => \Illuminate\Support\Carbon::parse($time)->timezone(config('app.timezone'))->format('j F Y, '.time_format()))
						@if ($test_reminder)
							<div class="alert alert-info" role="alert">{{ __('A test reminder to :email is scheduled for :time.', ['email' => $test_reminder['email'], 'time' => $format($test_reminder['at'])]) }}</div>
						@endif
						@if ($test_reminder_result)
							@if ($test_reminder_result['sent'])
								<div class="alert alert-success" role="alert">{{ __('The last test reminder was sent to :email at :time.', ['email' => $test_reminder_result['email'], 'time' => $format($test_reminder_result['at'])]) }}</div>
							@else
								<div class="alert alert-danger" role="alert">{{ __('The last test reminder to :email failed at :time. Check the logs.', ['email' => $test_reminder_result['email'], 'time' => $format($test_reminder_result['at'])]) }}</div>
							@endif
						@endif
						<div class="mb-3">
							<label class="form-label required" for="test_reminder_email">{{ __('Send to') }}</label>
							<input class="form-control @error('test_reminder_email') is-invalid @enderror" id="test_reminder_email" maxlength="255" name="test_reminder_email" required type="email" value="{{ old('test_reminder_email') }}">
							@error('test_reminder_email')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
						<div>
							<label class="form-label required" for="test_reminder_at">{{ __('Send at') }}</label>
							<x-forms.datetime-input id="test_reminder_at" :invalid="$errors->has('test_reminder_at')" name="test_reminder_at" required :value="old('test_reminder_at')" />
							@error('test_reminder_at')
								<x-forms.input-error :messages="$message" />
							@enderror
						</div>
					</div>
					<div class="card-footer text-end">
						<button class="btn btn-primary" type="submit">{{ __('Schedule test reminder') }}</button>
					</div>
				</form>
			@endfeature
		@endif

		@if ($checks && ! $failed)
			<div class="mt-3">
				@include('settings.checks')
			</div>
		@endif
	</div>
</x-layout>
