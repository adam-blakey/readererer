@props(['user'])

@can('approveDetails', $user)
	<div class="mt-3 alert alert-warning" role="alert">
		<div class="d-flex flex-wrap flex-md-nowrap align-items-center gap-2">
			<x-icon name="user-question" />
			<div class="flex-fill">
				<h4 class="alert-title">{{ __('Is :email really :name?', ['email' => $user->email ?? __('[none]'), 'name' => $user->name]) }}</h4>
				<div class="text-secondary">{{ __('Someone claimed this account by typing that address. They cannot see or change the personal details here until you approve them. If the address is wrong, correct it and set a new password, which logs them out.') }}</div>
			</div>
			<form method="POST" action="{{ route('users.details.approve', $user) }}">
				@csrf
				@method('PATCH')
				<button class="btn btn-primary" type="submit">{{ __('Approve') }}</button>
			</form>
		</div>
	</div>
@endcan
@cannot('viewDetails', $user)
	<div class="mt-3 alert alert-info" role="alert">{{ __('An admin needs to check that this account is yours before you can see or change its personal details, such as your address and emergency contact.') }}</div>
@endcannot
