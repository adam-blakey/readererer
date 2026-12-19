@props(['term_dates', 'ensembles', 'past' => false, 'registers_due' => collect()])

<x-layout>
	<div class="container-xl">
		@if ($registers_due->isNotEmpty())
			<x-card-row>
				<div class="col-md-12">
					<x-card>
						<div class="card-header">
							<h3 class="card-title">{{ __('Due now') }}</h3>
						</div>
						<div class="list-group list-group-flush">
							@foreach ($registers_due as $due)
								<div class="list-group-item">
									<div class="row align-items-center g-2">
										<div class="col">
											<x-term-date-link :term_date="$due['term_date']">{{ $due['term_date']->display_name }}</x-term-date-link>
											<div class="text-secondary">
												{{ $due['term_date']->is_concert ? $due['term_date']->concert_label : __('Rehearsal') }}@if ($due['term_date']->custom_name), {{ $due['term_date']->schedule_label }}@endif
											</div>
										</div>
										<div class="col-auto btn-list">
											@foreach ($due['ensembles'] as $ensemble)
												<a class="btn btn-primary btn-sm" href="{{ route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $due['term_date']]) }}">
													{{ config('app.readererer_single_ensemble') ? __('Take the register') : $ensemble->short_label }}
												</a>
											@endforeach
										</div>
									</div>
								</div>
							@endforeach
						</div>
					</x-card>
				</div>
			</x-card-row>
		@endif
		<x-card-row>
			<div class="col-md-12">
				<x-card>
					<div class="card-header">
						<ul class="nav nav-tabs card-header-tabs">
							@foreach ([__('Upcoming') => [false, [], 'calendar-event'], __('Past') => [true, ['past' => 1], 'history']] as $label => [$is_past, $query, $icon])
								<li class="nav-item">
									<a @class(['nav-link', 'active' => $past === $is_past]) href="{{ route('attendance.register.index', $query) }}" @if ($past === $is_past) aria-current="page" @endif>
										<span class="me-2 d-inline-flex"><x-icon name="{{ $icon }}" /></span>
										{{ $label }}
									</a>
								</li>
							@endforeach
						</ul>
					</div>
					<form method="GET" action="{{ url()->current() }}" class="card-body border-bottom py-3">
						@if ($past)
							<input name="past" type="hidden" value="1">
						@endif
						<x-forms.search-input />
					</form>
					<x-attendances.registers-table :$ensembles :$term_dates />
				</x-card>
			</div>
		</x-card-row>
		<x-per-page-select :paginator="$term_dates" />
		{{ $term_dates->links() }}
	</div>
</x-layout>
