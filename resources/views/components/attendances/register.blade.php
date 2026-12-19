@props(['ensemble', 'term_date', 'members', 'entries', 'polled_statuses', 'polled_dep_names', 'instrument_families', 'sortby'])

@use('App\Enums\AttendanceStatus')
@use('App\Enums\RegisterStatus')

@push('scripts')
	<script data-cfasync="false" src="/js/attendance-register.js"></script>
@endpush

@php
	$totals = register_status_totals($entries->toBase()->only($members->pluck('id')->all()), $members->count());

	$sort_options = [
	    'first_name' => __('First name'),
	    'last_name' => __('Last name'),
	    'instrument_family' => __('Instrument'),
	];

	// What the poll answer implies for the register, used by "Fill from poll"; a dep plays in the member's place.
	$register_status_from_poll = [
	    AttendanceStatus::Attending->value => RegisterStatus::Present,
	    AttendanceStatus::NotAttending->value => RegisterStatus::Absent,
	    AttendanceStatus::Depping->value => RegisterStatus::Present,
	];
@endphp

<div class="card-header flex-column flex-md-row align-items-start align-items-md-center gap-2 d-print-none">
	<div>
		<h2 class="mb-1 card-title">{{ $term_date->display_name }}</h2>
		<div class="list-inline list-inline-dots mb-0 text-secondary d-flex flex-wrap align-items-center">
			@if ($term_date->custom_name)
				<span class="list-inline-item">{{ $term_date->schedule_label }}</span>
			@endif
			<span class="list-inline-item">
				@if ($term_date->is_concert)
					<span class="badge bg-primary text-primary-fg">{{ __('Concert') }}</span>
				@else
					<span class="badge bg-gray text-muted">{{ __('Rehearsal') }}</span>
				@endif
			</span>
			<span class="list-inline-item">{{ $ensemble->name }}</span>
			<span class="list-inline-item">{{ $term_date->term->name }}</span>
			@if (config('app.readererer_setup_groups') && $term_date->setup_group != null)
				<span class="list-inline-item"><x-setup-group-badge :setup_group="$term_date->setup_group" :size="false" /></span>
			@endif
		</div>
	</div>
	<div class="ms-md-auto btn-list">
		<x-a class="btn btn-sm" href="{{ route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term_date->term]) }}#date-{{ $term_date->id }}">
			<x-icon name="square-check" />
			{{ __('Poll') }}
		</x-a>
		<div aria-label="{{ __('Sort members by') }}" class="btn-group" role="group">
			@foreach ($sort_options as $option => $label)
				<x-a class="btn btn-sm {{ $sortby === $option ? 'active' : '' }}" href="{{ route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $term_date, 'sortby' => $option]) }}">{{ $label }}</x-a>
			@endforeach
		</div>
	</div>
</div>

<div class="card-body border-bottom py-3">
	<div class="row g-2 align-items-center">
		<div class="col">
			<div class="btn-list">
				@foreach (RegisterStatus::cases() as $status)
					<span class="badge bg-{{ $status->color() }}-lt">{{ $status->label() }}: {{ $totals[$status->key()] }}</span>
				@endforeach
			</div>
		</div>
		<div class="col-12 col-md-auto d-print-none">
			<div class="btn-list">
				<button class="btn btn-sm" type="button" data-register-fill>
					<x-icon name="clipboard-check" />
					{{ __('Fill from poll') }}
				</button>
				<button class="btn btn-sm" type="button" data-register-set="{{ RegisterStatus::Present->value }}">
					<x-icon name="users-group" />
					{{ __('All present') }}
				</button>
				<button class="btn btn-sm" type="button" data-register-set="{{ RegisterStatus::Unmarked->value }}">
					<x-icon name="eraser" />
					{{ __('Clear') }}
				</button>
			</div>
		</div>
	</div>
</div>

<form action="{{ route('attendance.register.store', ['ensemble' => $ensemble, 'termDate' => $term_date, 'sortby' => $sortby]) }}" method="POST" data-dirty-check>
	@csrf
	<div class="table-responsive">
		<table class="table table-vcenter card-table" id="attendance-register" @if (Laravel\Pennant\Feature::active(App\Features\RegisterDepNotes::class)) data-append-poll-notes @endif>
			<thead>
				<tr>
					<th>{{ __('Member') }}</th>
					<th class="w-1 text-nowrap">{{ __('Said on the poll') }}</th>
					<th class="w-1 text-center">{{ __('Register') }}</th>
					<th>{{ __('Notes') }}</th>
				</tr>
			</thead>
			<tbody>
				@forelse ($members as $member)
					@php
						$entry = $entries->get($member->id);
						$status = $entry?->status ?? RegisterStatus::Unmarked;
						$polled = $polled_statuses->get($member->id) ?? AttendanceStatus::Unknown;
						$polled_register_status = $register_status_from_poll[$polled->effective()->value] ?? RegisterStatus::Unmarked;
						$polled_dep_name = $polled === AttendanceStatus::Depping ? $polled_dep_names->get($member->id) : null;
						$instrument_family = $instrument_families->get($member->pivot->instrument_family_id);
					@endphp
					<tr data-poll-status="{{ $polled_register_status->value }}" @if ($polled === AttendanceStatus::Depping) data-poll-note="{{ $polled_dep_name ? __('Dep: :name', ['name' => $polled_dep_name]) : __('Dep') }}" @endif>
						<td>
							<x-user-entry :add_route="false" :secondary_info="$instrument_family?->name ?? ''" :user="$member" show_setup_group="true" />
						</td>
						<td>
							@switch ($polled)
								@case (AttendanceStatus::Attending)
									<span class="badge bg-green-lt">{{ __('Attending') }}</span>
									@break
								@case (AttendanceStatus::NotAttending)
									<span class="badge bg-red-lt">{{ __('Not attending') }}</span>
									@break
								@case (AttendanceStatus::Depping)
									<span class="badge bg-lime-lt">{{ $polled_dep_name ? __('Sending a dep: :name', ['name' => $polled_dep_name]) : __('Sending a dep') }}</span>
									@break
								@default
									<span class="badge bg-secondary-lt">{{ __('No answer') }}</span>
							@endswitch
						</td>
						<td>
							<div aria-label="{{ __('Register status for :name', ['name' => $member->name]) }}" class="btn-group text-nowrap" role="group">
								@foreach ([RegisterStatus::Unmarked, ...RegisterStatus::choices()] as $choice)
									@php
										$input_id = 'status-'.$member->id.'-'.$choice->value;
									@endphp
									<input autocomplete="off" class="btn-check register-status" id="{{ $input_id }}" name="status[{{ $member->id }}]" type="radio" value="{{ $choice->value }}" @checked($status === $choice) />
									<label class="btn btn-sm btn-outline-{{ $choice->color() }}" for="{{ $input_id }}" @if ($choice === RegisterStatus::Unmarked) data-bs-toggle="tooltip" title="{{ $choice->label() }} — no attendance recorded" @else title="{{ $choice->label() }}" @endif>
										@if ($choice === RegisterStatus::Unmarked)
											—
										@else
											{{ $choice->label() }}
										@endif
									</label>
								@endforeach
							</div>
						</td>
						<td>
							<input class="form-control form-control-sm w-100 min-w-16" maxlength="255" name="notes[{{ $member->id }}]" placeholder="{{ __('Optional note') }}" type="text" value="{{ $entry?->notes }}" />
						</td>
					</tr>
				@empty
					<tr>
						<td colspan="4">{{ __('No members to take a register for. Add members with an instrument to :name first.', ['name' => $ensemble->name]) }}</td>
					</tr>
				@endforelse
			</tbody>
		</table>
	</div>

	@if ($members->isNotEmpty())
		<div class="card-footer d-print-none d-flex align-items-center">
			@php
				$last_marked = $entries->sortByDesc('updated_at')->first();
			@endphp
			@if ($last_marked)
				<span class="text-secondary">
					@if ($last_marked->marked_by)
						{{ __('Last saved :time by :name.', ['time' => $last_marked->updated_at->diffForHumans(), 'name' => $last_marked->marked_by->name]) }}
					@else
						{{ __('Last saved :time.', ['time' => $last_marked->updated_at->diffForHumans()]) }}
					@endif
				</span>
			@else
				<span class="text-secondary">{{ __('This register has not been taken yet.') }}</span>
			@endif
			<button class="ms-auto btn btn-primary" type="submit">{{ __('Save register') }}</button>
		</div>
	@endif
</form>
