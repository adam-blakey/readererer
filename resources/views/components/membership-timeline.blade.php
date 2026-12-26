@props(['memberships'])

<ul class="timeline timeline-simple">
	@foreach ($memberships as $membership)
		<li class="timeline-event">
			<div class="card timeline-event-card">
				<div class="card-body d-flex align-items-start gap-2">
					<div>
						<div class="fw-bold">{{ $membership->ensemble->name }}</div>
						<div>{{ $membership->instrumentFamily?->name ?? __('No instrument') }}</div>
						<div class="text-secondary">{{ $membership->dates_label }}</div>
					</div>
					@can('update', $membership)
						<a class="btn btn-sm ms-auto flex-shrink-0" href="{{ route('memberships.edit', $membership) }}">{{ __('Edit dates') }}</a>
					@endcan
				</div>
			</div>
		</li>
	@endforeach
</ul>
