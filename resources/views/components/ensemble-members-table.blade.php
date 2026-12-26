@props(['ensemble', 'members'])

@php($dates = Laravel\Pennant\Feature::active(App\Features\MembershipDates::class))

<div class="table-responsive">
	<table class="table table-vcenter card-table">
		<thead>
			<tr>
				<th>{{ __('Member') }}</th>
				<th>{{ __('Instrument family') }}</th>
				<th>{{ __('Seat') }}</th>
				@if ($dates)
					<th>{{ __('Dates') }}</th>
				@endif
				@if (config('app.readererer_setup_groups'))
					<th>{{ __('Setup group') }}</th>
				@endif
				@can('update', $ensemble)
					<th class="w-1"></th>
				@endcan
			</tr>
		</thead>
		<tbody>
			@foreach ($members as $member)
				<tr>
					<td>
						<div class="d-flex align-items-center">
							<x-avatar :user="$member" size="sm" />
							<div class="ps-2">
								<x-clickable-model :model="$member" />
								<div class="mt-1 small text-muted">{{ $member->role_description }}</div>
							</div>
						</div>
					</td>
					<td>{{ $member->pivot->instrumentFamily?->name ?? '-' }}</td>
					<td>{{ $member->pivot->seat ?: '-' }}</td>
					@if ($dates)
						<td>{{ $member->pivot->dates_label }}</td>
					@endif
					@if (config('app.readererer_setup_groups'))
						<td>
							@forelse ($member->setup_groups as $setup_group)
								<x-setup-group-badge :$setup_group />
							@empty
								-
							@endforelse
						</td>
					@endif
					@can('update', $ensemble)
						<td>
							@if ($dates)
								<x-membership-link :membership="$member->pivot" />
							@else
								<form method="POST" action="{{ route('ensembles.members.destroy', [$ensemble, $member]) }}" data-confirm="{{ __('Remove :member from :ensemble?', ['member' => $member->name, 'ensemble' => $ensemble->name]) }}">
									@csrf
									@method('DELETE')
									<button type="submit" class="btn btn-outline-danger btn-sm">{{ __('Remove') }}</button>
								</form>
							@endif
						</td>
					@endcan
				</tr>
			@endforeach
		</tbody>
	</table>
</div>
