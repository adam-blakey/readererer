@props(['page_name', 'test_reminder', 'test_reminder_result'])

<x-layout>
	<div class="container-xl">
		<form action="{{ route('settings.test-reminder') }}" class="card" method="POST">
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
	</div>
</x-layout>
