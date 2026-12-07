@include('settings.import-report', ['report' => $report])
@if ($report['leavers'])
	<h3>{{ __('No longer active in Membermojo') }}</h3>
	<ul>
		@foreach ($report['leavers'] as $name)
			<li>{{ $name }}</li>
		@endforeach
	</ul>
@endif
@if ($report['email_matches'] ?? [])
	<div class="alert {{ $report['linked_by_email'] ? 'alert-info' : 'alert-warning' }}" role="alert">
		<h4 class="alert-title">{{ $report['linked_by_email'] ? __('Linked to existing users by email address') : __('Not linked: matched only by email address') }}</h4>
		<p>{{ $report['linked_by_email'] ? __('Check each is the same person: they get the member\'s details and ensemble.') : __('The scheduled download never links users by email address. Check each is the same person, then upload the members download above to link them.') }}</p>
		<ul class="mb-0">
			@foreach ($report['email_matches'] as $match)
				<li>{{ $match }}</li>
			@endforeach
		</ul>
	</div>
@endif
