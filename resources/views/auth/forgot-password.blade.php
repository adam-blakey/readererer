@props(['page_name'])

<x-layout :show_nav_menu="false" :show_page_header="false">
	<div class="container py-4 container-tight">
		<div class="mb-4 text-center">
			<a class="navbar-brand" href=".">
				<x-logo />
			</a>
		</div>
		<form action="{{ route('password.email') }}" class="card card-md" method="POST">
			@csrf

			<div class="card-body">
				<h2 class="mb-4 text-center h2">{{ __('Forgot password') }}</h2>
				<x-forms.error-summary />
				@if (session('status'))
					<div class="alert alert-success" role="alert">{{ session('status') }}</div>
				@endif
				<p class="mb-4 text-secondary">{{ __('Enter your email address and your password will be reset and emailed to you.') }}</p>
				<div class="mb-3">
					<label class="form-label" for="email">{{ __('Email address') }}</label>
					<input class="form-control" id="email" name="email" placeholder="{{ __('Enter email') }}" required type="email" value="{{ old('email', auth()->user()?->email) }}">
					<x-forms.input-error :messages="$errors->get('email')" />
				</div>
				<div class="form-footer">
					<button class="btn btn-primary w-100" type="submit">
						<x-icon name="mail" />
						{{ __('Send me new password') }}
					</button>
				</div>
			</div>
		</form>
		<div class="mt-3 text-center text-secondary">
			@auth
				<a href="{{ route('dashboard') }}">{{ __('Back to the dashboard') }}</a>
			@else
				{!! __('Forget it, :link to the sign in screen.', ['link' => '<a href="'.route('login').'">'.e(__('send me back')).'</a>']) !!}
			@endauth
		</div>
	</div>
</x-layout>
