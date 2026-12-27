@props(['page_name', 'ensembles' => collect(), 'instrumentFamilies' => collect(), 'setupGroup' => null, 'polls' => collect(), 'nextRehearsal' => null, 'nextConcerts' => collect(), 'nextSetup' => null, 'nextVanDrive' => null, 'drivesTheVan' => false, 'attendanceUpdates' => null, 'notifications' => null, 'managementCards' => [], 'registersDue' => collect(), 'seatingToCheck' => collect(), 'detailsToApprove' => collect(), 'upcomingVanDrivers' => null, 'notices' => collect(), 'dismissedNotices' => collect()])

<x-layout>
	<div class="container-xl">
		@if (config('app.readererer_two_factor') === 'encourage' && ! auth()->user()->hasTwoFactor() && auth()->user()->can('useTwoFactor', App\Models\User::class))
			<div class="alert alert-warning" role="alert">
				<div class="d-flex flex-wrap align-items-center gap-2">
					<x-icon name="shield-lock" />
					<div class="flex-fill">
						<h4 class="alert-title">{{ __('Turn on two-factor authentication') }}</h4>
						<div class="text-secondary">{{ __('Protect your account by asking for a code from an authenticator app when you log in.') }}</div>
					</div>
					<a class="btn btn-primary" href="{{ route('two-factor.edit') }}">{{ __('Set up two-factor') }}</a>
				</div>
			</div>
		@endif
		@foreach($registersDue as $due)
			<div class="alert alert-info" role="alert">
				<div class="d-flex flex-wrap align-items-center gap-2">
					<x-icon name="list-check" />
					<div class="flex-fill">
						<h4 class="alert-title">{{ __('Take the register for :date', ['date' => $due['term_date']->display_name]) }}</h4>
						<div class="text-secondary">
							{{ $due['term_date']->is_concert ? $due['term_date']->concert_label : __('Rehearsal') }}@if($due['term_date']->custom_name), {{ $due['term_date']->schedule_label }}@endif
						</div>
					</div>
					<div class="btn-list">
						@foreach($due['ensembles'] as $ensemble)
							<a class="btn btn-primary" href="{{ route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $due['term_date']]) }}">
								{{ config('app.readererer_single_ensemble') ? __('Take the register') : $ensemble->short_label }}
							</a>
						@endforeach
					</div>
				</div>
			</div>
		@endforeach
		@foreach($seatingToCheck as $ensemble)
			<x-seat-problems :title="__('Check the seating plan of :ensemble', ['ensemble' => $ensemble->name])" :problems="$ensemble->seatProblems()">
				<a class="btn btn-primary" href="{{ route('ensembles.seating-plan.show', $ensemble) }}">{{ __('Open seating plan') }}</a>
			</x-seat-problems>
		@endforeach
		@if($detailsToApprove->isNotEmpty())
			<div class="alert alert-warning" role="alert">
				<div class="d-flex flex-wrap align-items-center gap-2">
					<x-icon name="user-question" />
					<div class="flex-fill">
						<h4 class="alert-title">{{ __('Check who claimed these accounts') }}</h4>
						<div class="text-secondary">{{ __('They typed their own email address, so they cannot see their personal details until you approve them.') }}</div>
					</div>
					<div class="btn-list">
						@foreach($detailsToApprove as $member)
							<a class="btn btn-primary" href="{{ route('users.show', $member) }}">{{ $member->name }}</a>
						@endforeach
					</div>
				</div>
			</div>
		@endif
		@foreach($notices as $notice)
			<div class="alert alert-info alert-dismissible" role="alert">
				@include('dashboard.notices.'.$notice)
				<form method="POST" action="{{ route('dashboard.notices.dismiss', $notice) }}">
					@csrf
					@method('PUT')
					<button class="btn-close" type="submit" aria-label="{{ __('Dismiss') }}"></button>
				</form>
			</div>
		@endforeach
		<x-card-row>
			@foreach($managementCards as $card)
				<div class="col-6 col-md-4 col-lg">
					<a href="{{ route($card['route']) }}" class="d-block text-reset text-decoration-none">
						<x-stat-card :icon="$card['icon']" :title="$card['title']" :value="$card['count'] ?? __('Manage')" />
					</a>
				</div>
			@endforeach
			<div class="w-100 m-0"></div>
			@if($ensembles->isEmpty())
				<div class="col-12">
					<x-card>
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Your ensembles') }}</h2>
						</div>
						<x-card-body>
							<p>{{ __('You are not currently a member of any ensembles.') }}</p>
							<p class="text-muted mb-0">{{ config('app.readererer_setup_groups') ? __("Your rehearsals, concerts, and setup groups will appear here once you've been added to an ensemble.") : __("Your rehearsals and concerts will appear here once you've been added to an ensemble.") }}</p>
						</x-card-body>
					</x-card>
				</div>
			@else
				@php($show_duties = config('app.readererer_setup_groups') || $drivesTheVan)
				<div @class(['col-md-8' => $show_duties, 'col-12' => ! $show_duties])>
					<x-card>
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Your ensembles') }}</h2>
						</div>
						<x-card-body>
							<div class="row row-cards">
								@foreach($ensembles as $ensemble)
									<div class="col-12 col-sm-6 col-md-4">
										<x-a route="ensembles.show" :$ensemble class="card text-center">
											<div class="card-body p-3">
												<span class="avatar avatar-xl mb-2" style="background-image: url('{{ $ensemble->image_url }}')"></span>
												<div class="fw-medium">{{ $ensemble->name }}</div>
												<div class="text-muted small">{{ $instrumentFamilies[$ensemble->pivot->instrument_family_id]->name ?? __('No part') }}</div>
												@if($ensemble->pivot->seat_row !== null && $ensemble->pivot->seat_column !== null)
													<div class="text-muted small">{{ __('Row :row, seat :seat', ['row' => $ensemble->pivot->seat_row, 'seat' => $ensemble->pivot->seat_column]) }}</div>
												@endif
											</div>
										</x-a>
									</div>
								@endforeach
							</div>
						</x-card-body>
					</x-card>

					<x-card class="mt-3">
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Your polls') }}</h2>
						</div>
						<x-card-body>
							@forelse($polls as $poll)
								<div class="d-flex align-items-center justify-content-between">
									<x-poll-entry :ensemble="$poll['ensemble']" :term="$poll['term']" />
									@if($ensembles->count() > 1)
										<div class="ms-2 small text-muted">{{ $poll['ensemble']->short_label }}</div>
									@endif
								</div>
							@empty
								{{ __('Nothing upcoming.') }}
							@endforelse
						</x-card-body>
					</x-card>

					<x-card class="mt-3">
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Upcoming rehearsals and concerts') }}</h2>
						</div>
						<x-card-body>
							<div class="card-title">{{ __('Next rehearsal') }}</div>
							<x-rehearsal-entry :ensembles="$ensembles" :term_date="$nextRehearsal" />
						</x-card-body>
						<x-card-body>
							<div class="card-title">{{ __('Your next concerts') }}</div>
							@if($nextConcerts->count() === 0)
								<x-rehearsal-entry :term_date="null" />
							@else
								@foreach($nextConcerts as $concert)
									<div class="d-flex align-items-center justify-content-between py-1">
										<div>
											<x-rehearsal-entry :ensembles="$ensembles" :term_date="$concert" />
										</div>
										@unless (config('app.readererer_single_ensemble'))
											<div class="ms-2 small text-muted">{{ $concert->concert_ensemble_short_names }}</div>
										@endunless
									</div>
								@endforeach
							@endif
						</x-card-body>
					</x-card>
				</div>
				@if($show_duties)
				<div class="col-md-4">
					@if(config('app.readererer_setup_groups'))
					<x-card>
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ trans_choice('Your setup group|Your setup groups', max($setupGroups->count(), 1)) }}</h2>
						</div>
						<x-card-body>
							@forelse($setupGroups as $setupGroup)
								<div @class(['d-flex align-items-center', 'mt-2' => ! $loop->first])>
									<x-setup-group-badge :setup_group="$setupGroup" />
									<span class="ms-2">{{ $setupGroup->name }}</span>
								</div>
							@empty
								<p class="text-muted mb-0">{{ __('You are not assigned to a setup group.') }}</p>
							@endforelse
						</x-card-body>
						@if($setupGroups->isNotEmpty())
							<x-card-body>
								<div class="card-title">{{ __('Next time your group is setting up') }}</div>
								<x-rehearsal-entry :term_date="$nextSetup" />
							</x-card-body>
						@endif
					</x-card>
					@endif

					@if($drivesTheVan)
						<x-card :class="config('app.readererer_setup_groups') ? 'mt-3' : ''">
							<div class="card-header">
								<h2 class="mb-0 card-heading">{{ __("Next time you're driving the van") }}</h2>
							</div>
							<x-card-body>
								<x-rehearsal-entry :term_date="$nextVanDrive" />
							</x-card-body>
						</x-card>
					@endif
				</div>
				@endif
			@endif

			@if($upcomingVanDrivers)
				<div class="col-12">
					<x-card>
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Upcoming rehearsals') }}</h2>
						</div>
						<x-term-dates-table :term_dates="$upcomingVanDrivers" />
					</x-card>
				</div>
			@endif

			@if($attendanceUpdates)
				<div class="col-12">
					<x-card>
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Attendance updates') }}</h2>
							<div class="card-actions">
								<a href="{{ route('attendance.index') }}">{{ __('View all') }}</a>
							</div>
						</div>
						<x-attendances.table :attendances="$attendanceUpdates" />
					</x-card>
				</div>
			@endif

			@if($notifications)
				<div class="col-12">
					<x-card>
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Notifications') }}</h2>
							<div class="card-actions">
								<a href="{{ route('notifications.index') }}">{{ __('View all') }}</a>
							</div>
						</div>
						<x-notifications.table :logs="$notifications" sortable />
					</x-card>
				</div>
			@endif
		</x-card-row>

		@if($dismissedNotices->isNotEmpty())
			<div class="accordion mt-3">
				<div class="accordion-item">
					<h2 class="accordion-header">
						<button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#dismissed-notices" aria-expanded="false" aria-controls="dismissed-notices">
							{{ __('Dismissed notices') }}
							<div class="accordion-button-toggle"><x-icon name="chevron-down" /></div>
						</button>
					</h2>
					<div id="dismissed-notices" class="accordion-collapse collapse">
						<div class="accordion-body">
							@foreach($dismissedNotices as $notice)
								<div @class(['border-top pt-3 mt-3' => ! $loop->first])>
									@include('dashboard.notices.'.$notice)
								</div>
							@endforeach
						</div>
					</div>
				</div>
			</div>
		@endif
	</div>
</x-layout>
