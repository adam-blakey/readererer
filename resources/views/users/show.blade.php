@props(['user', 'instrument_families'])

@php($shown = Gate::allows('viewDetails', $user) ? config('app.readererer_shown_user_fields') : [])

<x-layout>
    <div class="container">
        <div class="row g-2 align-items-center">
            <div class="col-auto">
                <span class="rounded avatar avatar-lg" style="background-image: url('{{ $user->image_url }}')"></span>
            </div>
            <div class="col">
                <h1 class="my-0 font-bold">{{ $user->name }}</h1>
                <span class="badge {{ $user->role?->badgeClass() ?? 'bg-blue text-blue-fg' }}">{{ $user->role_description }}</span>
            </div>
            <div class="col-12 col-md-auto ms-auto">
                <div class="btn-list">
                    @if ($user->trashed())
                        @can('restore', $user)
                            <form method="POST" action="{{ route('users.restore', $user) }}" data-confirm="{{ __('Are you sure you want to unarchive this record?') }}">
                                @csrf
                                @method('PATCH')
                                <button type="submit" class="btn btn-outline-success">
                                    <x-icon name="restore" />
                                    {{ __('Unarchive') }}
                                </button>
                            </form>
                        @endcan
                    @else
                    <x-a aria-label="{{ __('Edit') }}" class="btn" :route="'users.edit'" :user="$user">
                        <x-icon name="pencil" />
                        {{ __('Edit') }}
                    </x-a>
                    @can('resetPassword', $user)
                        @if ($user->role !== App\Enums\UserRole::Ensemble && filled($user->email))
                            <form method="POST" action="{{ route('users.password-reset-link', $user) }}" data-confirm="{{ __('Email :email a link to choose a new password?', ['email' => $user->email]) }}">
                                @csrf
                                <button type="submit" class="btn">
                                    <x-icon name="mail" />
                                    {{ __('Send reset email') }}
                                </button>
                            </form>
                        @endif
                        <x-a class="btn" :route="'users.password.edit'" :user="$user">
                            <x-icon name="key" />
                            {{ __('Set password') }}
                        </x-a>
                        @if ($user->hasTwoFactor())
                            <form method="POST" action="{{ route('users.two-factor.destroy', $user) }}" data-confirm="{{ __('Turn off two-factor authentication for :name?', ['name' => $user->name]) }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn">
                                    <x-icon name="shield-off" />
                                    {{ __('Turn off two-factor') }}
                                </button>
                            </form>
                        @endif
                    @endcan
                    @endif
                    @can('erase', $user)
                        <a href="#" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#modal-erase-user">
                            <x-icon name="trash" />
                            {{ __('Delete') }}
                        </a>
                    @endcan
                </div>
            </div>
        </div>
        @if ($user->trashed())
            <div class="mt-3 alert alert-warning" role="alert">{{ __('This user is archived. Unarchive them to let them log in again, or erase their personal data permanently.') }}</div>
        @endif
        <x-details-locked :$user />
        @error('reset_link')
            <div class="mt-3 alert alert-danger" role="alert">{{ $message }}</div>
        @enderror
        @error('email')
            <div class="mt-3 alert alert-danger" role="alert">{{ $message }}</div>
        @enderror
    </div>

	<div class="page-body">
		<div class="container-xl">
			<div class="row g-3">
				<div class="col-lg-4">
					<div class="mb-3 card">
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Ensembles (:count)', ['count' => $user->ensembles->count()]) }}</h2>
						</div>
						<div class="card-body">
							@foreach ($user->ensembles as $ensemble)
 							<p>
 								<x-a :route="'ensembles.show'" :ensemble="$ensemble">{{ $ensemble->name }}</x-a>: <strong>{{ $instrumentFamilies[$ensemble->pivot->instrument_family_id]->name ?? __('[none]') }} {{ ($ensemble->pivot->seat_column == null or $ensemble->pivot->seat_row == null) ? '' : '(' . $ensemble->pivot->seat_row . $ensemble->pivot->seat_column . ')' }}</strong>
 							</p>
							@endforeach
						</div>
					</div>
					@if ($memberships->isNotEmpty())
						<div class="mb-3 card">
							<div class="card-header">
								<h2 class="mb-0 card-heading">{{ __('Membership history') }}</h2>
							</div>
							<div class="card-body">
								<x-membership-timeline :$memberships />
							</div>
						</div>
					@endif
				</div>
				<div class="col-lg-4">
					<div class="row row-cards">
						<div class="col-12">
							<div class="card">
								<div class="card-header">
									<h2 class="mb-0 card-heading">{{ __('Personal details') }}</h2>
								</div>
								<div class="card-body">
									<div class="mb-2">
										<x-icon name="id" />
										{{ __('ID') }}:
										<strong>{{ $user->id }}</strong>
									</div>
									<div class="mb-2">
										<x-icon name="user" />
										{{ __('Name') }}:
										<strong>{{ $user->name }}</strong>
									</div>
                                    <div class="mb-2">
                                        <x-icon name="keyboard" />
                                        {{ __('Username') }}:
                                        <strong>{{ $user->username }}</strong>
                                    </div>
									<div class="mb-2">
										<x-icon name="mail" />
										{{ __('Email') }}:
										<strong>{{ $user->email }}</strong>
									</div>
									@if ($user->role !== App\Enums\UserRole::Ensemble)
										<div class="mb-2">
											<x-icon name="shield-lock" />
											{{ __('Two-factor authentication') }}:
											<strong>{{ $user->hasTwoFactor() ? __('On') : __('Off') }}</strong>
										</div>
									@endif
									@if (in_array('phone_number', $shown))
										<div class="mb-2">
											<x-icon name="phone" />
											{{ __('Phone number') }}:
											<strong>{{ $user->phone_number }}</strong>
										</div>
									@endif
									@if (in_array('address', $shown))
										<div class="mb-2">
											<x-icon name="pin" />
											{{ __('Address') }}:
											<strong>{{ $user->full_address }}</strong>
										</div>
									@endif
									@if (in_array('emergency_contact', $shown))
										<div class="mb-2">
											<x-icon name="building-hospital" />
											{{ __('Emergency contact details') }}:
											<strong>{{ $user->emergency_contact_details }}</strong>
										</div>
									@endif
									@if (in_array('date_of_birth', $shown))
										<div class="mb-2">
											<x-icon name="cake" />
											{{ __('Date of birth') }}:
											<strong>{{ $user->date_of_birth?->format('j F Y') }}</strong>
										</div>
									@endif
									@if (in_array('date_of_birth', $shown))
										<div class="mb-2">
											<x-icon name="glass" />
											{{ __('Over 18') }}:
											<strong>{{ $user->is_over_18 ? __('Yes') : __('No') }}</strong>
										</div>
									@endif
								</div>
							</div>
						</div>
					</div>
				</div>
				<div class="col-lg-4">
					<div class="row row-cards">
						<div class="col-12">
							<div class="card">
								<div class="card-header">
									<h2 class="mb-0 card-heading">{{ __('Additional info') }}</h2>
								</div>
								<div class="card-body">
									@if (config('app.readererer_setup_groups'))
									<div class="mb-2">
										<x-icon name="users-group" />
										{{ __('Setup groups') }}:
										<strong>
											@forelse ($user->setup_groups as $setupGroup)
												<x-a :route="'setupgroups.show'" :setupGroup="$setupGroup">{{ $setupGroup->label }}</x-a>{{ $loop->last ? '' : ',' }}
											@empty
												{{ __('No setup group') }}
											@endforelse
										</strong>
									</div>
									@if (config('app.readererer_van_drivers'))
									<div class="mb-2">
										<x-icon name="truck" />
										{{ __('Van driver for') }}:
										<strong>{{ $user->van_driver_groups->pluck('name')->join(', ') ?: __('None') }}</strong>
									</div>
									@endif
									@endif
									@if (in_array('has_photo_permission', $shown))
										<div class="mb-2">
											<x-icon name="camera" />
											{{ __('Photograph permission') }}:
											<strong>{{ $user->has_photo_permission ? __('Yes') : __('No') }}</strong>
										</div>
									@endif
									@if (in_array('is_gift_aiding_subs', $shown))
										<div class="mb-2">
											<x-icon name="gift" />
											{{ __('Gift aid subs') }}:
											<strong>{{ $user->is_gift_aiding_subs ? __('Yes') : __('No') }}</strong>
										</div>
									@endif
									@if ($user->member_since)
										<div class="mb-2">
											<x-icon name="calendar" />
											{{ __('Member since') }}:
											<strong>{{ $user->member_since->format('j F Y') }}</strong>
										</div>
									@endif
									@if ($user->membership_expires_on)
										<div class="mb-2">
											<x-icon name="calendar" />
											{{ __('Membership expires') }}:
											<strong>{{ $user->membership_expires_on->format('j F Y') }}</strong>
										</div>
									@endif
									@unless (config('app.readererer_setup_groups') || in_array('has_photo_permission', $shown) || in_array('is_gift_aiding_subs', $shown) || $user->member_since || $user->membership_expires_on)
										<p class="text-secondary mb-0">{{ __('No additional info available') }}</p>
									@endunless
								</div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
	</div>
    @can('erase', $user)
        <x-modals.erase-user :user="$user" />
    @endcan
</x-layout>
