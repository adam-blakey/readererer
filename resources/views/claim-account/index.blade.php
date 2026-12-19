@props(['users'])

<x-layout>
	<div class="page-body">
		<div class="container-xl">
			<x-forms.error-summary />
			<div class="card">
				<div class="card-header">
					<div>
						<h2 class="mb-0 card-title">{{ __('Find yourself') }}</h2>
						<div class="text-secondary">{{ __('Find your name and select Claim. We will email you a link to log in and choose a password.') }}</div>
					</div>
				</div>
				<form method="GET" action="{{ url()->current() }}" class="card-body border-bottom py-3">
					<x-forms.search-input />
				</form>
				<div class="table-responsive">
					<table class="table table-vcenter card-table">
						<thead>
							<tr>
								<th><x-larasort-link :display_name="__('First name')" name="first_name" /></th>
								<th><x-larasort-link :display_name="__('Last name')" name="last_name" /></th>
								<th class="w-1"><x-larasort-link :display_name="__('Account')" name="last_login_at" /></th>
							</tr>
						</thead>
						<tbody>
							@forelse ($users as $user)
								<tr>
									<td>{{ $user->first_name }}</td>
									<td>{{ $user->last_name }}</td>
									<td class="text-nowrap">
										@php($claim = Gate::inspect('claim', $user))
										@if ($claim->denied())
											<span class="text-secondary">{{ $claim->message() }}</span>
										@elseif (blank($user->email))
											<form method="POST" action="{{ route('claim-account.store', $user) }}" class="d-flex gap-2" data-confirm="{{ __('Email a login link to this address for :name?', ['name' => $user->name]) }}">
												@csrf
												<input type="email" name="email" class="form-control form-control-sm w-auto" size="30" placeholder="{{ __('Your email address') }}" aria-label="{{ __('Email address for :name', ['name' => $user->name]) }}" maxlength="255" required>
												<button type="submit" class="btn btn-primary btn-sm">{{ __('Claim') }}</button>
											</form>
										@else
											<form method="POST" action="{{ route('claim-account.store', $user) }}" class="d-flex align-items-center gap-2" data-confirm="{{ __('Email a login link to :name?', ['name' => $user->name]) }}">
												@csrf
												<button type="submit" class="btn btn-primary btn-sm">{{ __('Claim') }}</button>
												<span class="text-secondary">{{ __('We will email a login link to the address we already have.') }}</span>
											</form>
										@endif
									</td>
								</tr>
							@empty
								<tr><td colspan="3" class="text-muted">{{ request()->filled('search') ? __('No results found.') : __('This ensemble has no members yet.') }}</td></tr>
							@endforelse
						</tbody>
					</table>
				</div>
			</div>
		</div>
	</div>
</x-layout>
