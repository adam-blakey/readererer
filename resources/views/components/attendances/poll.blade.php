@props(['members', 'dates_outside_membership', 'term', 'term_dates', 'instrument_families', 'van_driver_ids', 'ensemble', 'sortby', 'sortdir' => 'asc', 'ended' => false, 'next_term' => null])

@push('scripts')
	<script data-cfasync="false" src="/js/three-state-checkbox.js"></script>
@endpush

@php
	$assume_attending = config('app.readererer_assume_attending');
	$allow_change_to_unknown = config('app.readererer_allow_change_to_unknown');
	$repeating_headings = config('app.readererer_repeating_headings');

	$sort_options = array_filter([
	    'first_name' => __('First name'),
	    'last_name' => __('Last name'),
	    'instrument_family' => __('Instrument'),
	    'setup_group' => config('app.readererer_setup_groups') ? __('Setup group') : null,
	]);
	$sortby = array_key_exists($sortby, $sort_options) ? $sortby : 'first_name';

	switch ($sortby) {
	    case 'last_name':
	        $members = $members->sortBy(fn ($member) => [$member->last_name, $member->first_name]);
	        $sort_attribute = 'last_name_initial';
	        break;
	    case 'instrument_family':
	        $members = $members->sortBy(fn ($member) => [$instrument_families->get($member->pivot->instrument_family_id)?->name, $member->first_name]);
	        $sort_attribute = 'instrument_family';
	        break;
	    case 'setup_group':
	        $members = $members->sortBy(fn ($member) => [$member->setup_groups->first()?->week ?? PHP_INT_MAX, $member->setup_groups->pluck('label')->join(', '), $member->first_name]);
	        $sort_attribute = 'setup_group';
	        break;
	    default:
	        $members = $members->sortBy(fn ($member) => [$member->first_name, $member->last_name]);
	        $sort_attribute = 'first_name_initial';
	        break;
	}

	if ($sortdir === 'desc') {
	    $members = $members->reverse();
	}

	$spans_multiple_years = $term->earliest_date?->year != $term->latest_date?->year;

	$can_take_registers = Gate::allows('viewAny', App\Models\RegisterEntry::class);
	$locked_ids = $term_dates->filter->isLockedFor(auth()->user())->pluck('id');
	$locked_by_reminders = $term_dates->contains(fn ($term_date) => $locked_ids->contains($term_date->id) && $term_date->isLockedByReminders() && $term_date->start_datetime->isFuture());

	$self = auth()->user()?->role !== App\Enums\UserRole::Ensemble ? $members->firstWhere('id', auth()->id()) : null;
	$guest = auth()->user()?->role === App\Enums\UserRole::Guest;
	$own_view = $self && ($guest || auth()->user()->setting('poll_own_view', false));
	$focus = ! $own_view ? $members->firstWhere('id', (int) request()->query('member')) : null;
	$shown = $focus ?? ($own_view ? $self : null);
	$show_registers = $can_take_registers && $term_dates->isNotEmpty();

	// Dates away from the term's default location are marked with footnote symbols, doubled once they run out (*, †, … then **, ††, …).
	$footnote_symbols = ['*', '†', '‡', '§', '¶', '‖'];
	$other_locations = $term_dates->map->inferred_location->filter()->unique('id')
		->reject(fn ($location) => $location->is($term->location))->values();
	$location_symbols = $other_locations->mapWithKeys(fn ($location, $index) => [
		$location->id => str_repeat($footnote_symbols[$index % count($footnote_symbols)], intdiv($index, count($footnote_symbols)) + 1),
	]);

	// Worked out once per date rather than in every member's row, as the poll has a cell for each member and date.
	$date_cells = $term_dates->map(fn ($term_date) => [
	    'term_date' => $term_date,
	    'id' => $term_date->id,
	    'class' => $term_date->concert_ensembles->contains($ensemble) ? 'bg-primary-subtle' : '',
	    'setup_group_id' => $term_date->setup_group?->id,
	    'van_driver_id' => $van_driver_ids->get($term_date->id),
	    'locked' => $locked_ids->contains($term_date->id),
	]);
@endphp

<div class="card-header flex-wrap row-gap-1 d-print-none">
	<h2 class="mb-0 card-title">{{ $ensemble->name }}: {{ $term->name }}</h2>
	<div class="ms-auto btn-list gap-1 align-items-center">
		@unless ($shown)
			<div aria-label="{{ __('Sort members by') }}" class="btn-group flex-wrap col-12 col-sm-auto" role="group">
				@foreach ($sort_options as $option => $label)
					<x-a class="btn btn-sm {{ $loop->last ? 'col' : 'col-6' }} col-sm-auto {{ $sortby === $option ? 'active' : '' }}" href="{{ route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term, 'sortby' => $option, 'sortdir' => $sortdir]) }}">{{ $label }}</x-a>
				@endforeach
				<x-a class="btn btn-sm btn-icon col-auto" href="{{ route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term, 'sortby' => $sortby, 'sortdir' => $sortdir === 'desc' ? 'asc' : 'desc']) }}" aria-label="{{ $sortdir === 'desc' ? __('Sort ascending') : __('Sort descending') }}" title="{{ $sortdir === 'desc' ? __('Sort ascending') : __('Sort descending') }}">
					<x-icon :name="$sortdir === 'desc' ? 'sort-descending' : 'sort-ascending'" />
				</x-a>
			</div>
		@endunless
			@if ($self && ! $guest && ! $focus)
				<form action="{{ route('attendance.poll.view') }}" method="POST">
					@csrf
					@method('PUT')
					<input name="own" type="hidden" value="0">
					<label class="form-check form-switch mb-0">
						<input class="form-check-input" name="own" data-submit-on-change type="checkbox" value="1" @checked($own_view)>
						<span class="form-check-label">{{ __('Only show me') }}</span>
					</label>
				</form>
			@endif
			@if ($show_registers)
				<div class="dropdown">
					<button aria-expanded="false" class="btn btn-sm dropdown-toggle" data-bs-toggle="dropdown" type="button">
						<x-icon name="list-check" />
						{{ __('Register') }}
					</button>
					<div class="dropdown-menu dropdown-menu-end">
						@foreach ($term_dates as $term_date)
							<a class="dropdown-item" href="{{ route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $term_date]) }}">
								{{ $term_date->date_label }}
								@if ($term_date->custom_name)
									<span class="text-secondary">{{ $term_date->custom_name }}</span>
								@endif
								@if ($term_date->is_concert)
									<span class="ms-1 badge bg-primary-lt">{{ __('Concert') }}</span>
								@endif
							</a>
						@endforeach
					</div>
				</div>
			@endif
	</div>
</div>

@if ($term->location or $other_locations->isNotEmpty())
	<div class="card-body py-2 border-bottom">
		<div class="list-inline list-inline-dots mb-0">
			<span class="list-inline-item"><x-icon name="map-pin" /> {{ __('Locations') }}: <x-location-link :location="$term->location" /></span>
			@foreach ($other_locations as $location)
				<span class="list-inline-item"><strong>{{ $location_symbols[$location->id] }}</strong> <x-location-link :location="$location" /></span>
			@endforeach
		</div>
	</div>
@endif

@if (! $own_view)
	<div data-poll-view="{{ $ensemble->id }}" data-poll-member="{{ $focus?->id }}" hidden></div>
@endif

@if ($focus)
	<div class="card-body">
		<div class="alert alert-info mb-0" role="alert">
			{{ __('Showing only :name.', ['name' => $focus->name]) }}
			<a href="{{ route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term, 'sortby' => $sortby, 'sortdir' => $sortdir, 'member' => 'all']) }}">{{ __('Show everyone') }}</a>
		</div>
	</div>
@endif

@if ($ended)
	<div class="card-body">
		<div class="alert alert-info mb-0" role="alert">
			{{ __('This poll has ended.') }}
			@if ($next_term)
				<a href="{{ route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $next_term]) }}">{{ __('Go to the :term poll', ['term' => $next_term->name]) }}</a>
			@endif
		</div>
	</div>
@endif

@if ($locked_by_reminders)
	<div class="card-body">
		<div class="alert alert-info mb-0" role="alert">{{ __("Replies close when a date's reminders are sent. Ask an admin to change a closed reply.") }}</div>
	</div>
@endif

<div class="table-responsive">
	<form action="{{ route('attendance.poll.store', ['ensemble' => $ensemble, 'term' => $term]) }}" method="POST" data-dirty-check>
		@csrf
		@if ($errors->any())
			<div class="card-body">
				<x-forms.error-summary />
			</div>
		@endif
		@if ($shown)
		<table class="table table-vcenter card-table text-nowrap">
			<thead>
				<tr>
					<th>{{ __('Date') }}</th>
					<th class="w-1 text-center">{{ $shown->name }}</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($term_dates as $term_date)
					@php
						$setup_group = $term_date->setup_group ? $shown->setup_groups->find($term_date->setup_group->id) : null;
						$is_van_driver = $van_driver_ids->get($term_date->id) === $shown->id;
						$attendance = $shown->latestAttendanceFor($term_date, $ensemble);
					@endphp
					<tr>
						<td class="{{ $term_date->concert_ensembles->contains($ensemble) ? 'bg-primary-subtle' : '' }}" data-term-date="{{ $term_date->id }}">
							<span @class(['text-secondary text-decoration-line-through' => $term_date->start_datetime->isPast()])>{{ $term_date->full_name }}</span>
							@if ($symbol = $location_symbols[$term_date->inferred_location?->id] ?? null)
								<strong title="{{ $term_date->location_label }}">{{ $symbol }}</strong>
							@endif
							@if ($term_date->is_concert)
								<span class="ms-1 badge bg-primary-lt">{{ __('Concert') }}</span>
							@endif
							@if ($setup_group and config('app.readererer_setup_groups'))
								<span class="ms-1 badge rounded-pill bg-{{ $setup_group->color->cssClass() }} text-{{ $setup_group->color->cssClass() }}-fg">{{ __('Setup group :week', ['week' => $setup_group->week]) }}</span>
							@endif
							@if ($is_van_driver)
								<span class="ms-1 badge rounded-pill bg-secondary text-secondary-fg"><x-icon name="truck" /> {{ __('Van driver') }}</span>
							@endif
						</td>
						<td class="w-1 text-center {{ $term_date->concert_ensembles->contains($ensemble) ? 'bg-primary-subtle' : '' }}" data-term-date="{{ $term_date->id }}">
							@if (in_array($term_date->id, $dates_outside_membership[$shown->id], true))
								<span class="text-secondary" title="{{ __('Not a member on this date') }}">–</span>
							@else
								<x-forms.input-three-state-checkbox :$allow_change_to_unknown :$assume_attending :member_id="$shown->id" :status="$attendance?->status ?? App\Enums\AttendanceStatus::Unknown" :dep_name="$attendance?->dep_name" :term_date_id="$term_date->id" :$setup_group :$is_van_driver :locked="$locked_ids->contains($term_date->id)" />
							@endif
						</td>
					</tr>
				@endforeach
				<tr>
					<td class="align-right" colspan="2">
						<button class="btn btn-primary" type="submit">{{ __('Save') }}</button>
					</td>
				</tr>
			</tbody>
		</table>
		@else
		<table class="table table-vcenter card-table text-nowrap datatable">
			<tbody>
				@php
					$prev_sort_value = null;
					$totals = $term_dates->mapWithKeys(fn ($term_date) => [$term_date->id => member_status_totals($members->reject(fn ($member) => in_array($term_date->id, $dates_outside_membership[$member->id], true)), $term_date, $ensemble)]);
				@endphp
				@foreach ($members as $member)
					@php
						$sort_value = match ($sort_attribute) {
						    'instrument_family' => $instrument_families->get($member->pivot->instrument_family_id)?->name,
						    'setup_group' => $member->setup_groups->pluck('label')->join(', ') ?: __('No setup group'),
						    default => $member->$sort_attribute,
						};
					@endphp

					@if ($repeating_headings and $sort_value != $prev_sort_value or $loop->first)
						<thead>
                            <x-attendances.heading :$term_dates :show_year="$spans_multiple_years" :ensemble="$ensemble" :$location_symbols />
						</thead>
					@endif
					@if ($loop->first)
						<x-attendances.totals-row :$ensemble :$term_dates :$totals />
					@endif
					@if ($repeating_headings and $sort_value != $prev_sort_value)
						<tr>
							<td>{{ $sort_value }}</td>
							@foreach ($date_cells as $cell)
                                <td class="w-1 {{ $cell['class'] }}" data-term-date="{{ $cell['id'] }}"></td>
							@endforeach
						</tr>
					@endif

					<tr>
						<td>
							<div class="d-flex align-items-center">
								<a class="text-reset text-decoration-none" href="{{ route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term, 'sortby' => $sortby, 'sortdir' => $sortdir, 'member' => $member->id]) }}" title="{{ __('Show only :name', ['name' => $member->name]) }}">
									<x-user-entry :add_route="false" :secondary_info="$instrument_families->get($member->pivot->instrument_family_id)?->name ?? ''" :user="$member" show_setup_group="true" />
								</a>
								@php
									$last_updated = $member->lastAttendanceUpdateIn($ensemble);
								@endphp
								<a class="btn btn-sm btn-ghost text-secondary ms-auto d-print-none" href="{{ route('attendance.poll.history', ['ensemble' => $ensemble, 'term' => $term, 'user' => $member]) }}" aria-label="{{ __('View edit history for :name', ['name' => $member->name]) }}" title="{{ __('View edit history') }}" data-bs-toggle="tooltip">
									<x-icon name="history" />
									{{ $last_updated?->diffForHumans(short: true) ?? __('Never') }}
								</a>
							</div>
						</td>
						@php
							$member_id = $member->id;
						@endphp
						@foreach ($date_cells as $cell)
							@if (in_array($cell['id'], $dates_outside_membership[$member_id], true))
								<td class="w-1 text-center {{ $cell['class'] }}" data-term-date="{{ $cell['id'] }}"><span class="text-secondary" title="{{ __('Not a member on this date') }}">–</span></td>
								@continue
							@endif
                            <td class="w-1 {{ $cell['class'] }}" data-term-date="{{ $cell['id'] }}">
								@php
									$attendance = $member->latestAttendanceFor($cell['term_date'], $ensemble);
									$setup_group = $cell['setup_group_id'] === null ? null : $member->setup_groups->find($cell['setup_group_id']);
								@endphp
								<x-forms.input-three-state-checkbox :$allow_change_to_unknown :$assume_attending :$member_id :status="$attendance?->status ?? App\Enums\AttendanceStatus::Unknown" :dep_name="$attendance?->dep_name" :term_date_id="$cell['id']" :$setup_group :is_van_driver="$cell['van_driver_id'] === $member_id" :locked="$cell['locked']" />
							</td>
						@endforeach
					</tr>

					@php
						$prev_sort_value = $sort_value;
					@endphp
				@endforeach
				<x-attendances.totals-row :$ensemble :$term_dates :$totals />
				<tr>
					<td class="align-right" colspan="{{ $term_dates->count() + 1 }}">
						<button class="btn btn-primary" type="submit">{{ __('Save') }}</button>
					</td>
				</tr>
			</tbody>
		</table>
		@endif
	</form>
</div>
