@props(['page_name'])

@php($with_email = \Laravel\Pennant\Feature::active(\App\Features\LoginWithEmail::class))

@push('scripts')
	<script data-cfasync="false" src="/js/toggle-password-visibility.js"></script>
@endpush

<x-layout :show_nav_menu="false" :show_page_header="false">
	<div class="container-xl">
		<x-card-row>
			<div class="col-md-12">
				<div class="container py-4 container-tight">
					<div class="mb-4 text-center">
						{{-- Explicit tab order (1..7) puts "I forgot password" last. A positive tabindex
						     precedes natural order, so every focusable element must be numbered. --}}
						<x-a :route="'home'" tabindex="1">
							<x-logo />
						</x-a>
					</div>
					<div class="card card-md">
						<div class="card-body">
							<h2 class="mb-4 text-center h2">{{ __('Login to your account') }}</h2>
							@if (session('status'))
								<div class="alert alert-success" role="alert">{{ session('status') }}</div>
							@endif
							<form action="{{ route('login', request()->only('redirect', 'parameters')) }}" method="POST">
								@csrf
								<x-forms.error-summary />

								<div class="mb-3">
									<label class="form-label" for="username">{{ $with_email ? __('Username or email') : __('Username') }}</label>
									<input autocomplete="username" class="form-control" id="username" name="username" placeholder="{{ $with_email ? __('Your username or email address') : __('Your username') }}" required tabindex="2" type="text" value="{{ old('username') }}">
									<x-forms.input-error :messages="$errors->get('username')" />
								</div>
								<div class="mb-2">
									<label class="form-label" for="password">
										{{ __('Password') }}
										<span class="form-label-description">
 										<x-a :route="'password.request'" tabindex="7">{{ __('I forgot password') }}</x-a>
										</span>
									</label>
									<div class="input-group input-group-flat">
										<input autocomplete="current-password" class="form-control" id="password" name="password" placeholder="{{ __('Your password') }}" required tabindex="3" type="password">
										<span class="input-group-text">
											<a aria-label="{{ __('Show password') }}" class="cursor-pointer link-secondary" data-bs-original-title="{{ __('Show password') }}" data-bs-toggle="tooltip" id="toggle-password-show">
												<x-icon name="eye" />
											</a>
											<a aria-label="{{ __('Hide password') }}" class="hidden cursor-pointer link-secondary" data-bs-original-title="{{ __('Hide password') }}" data-bs-toggle="tooltip" id="toggle-password-hide">
												<x-icon name="eye-closed" />
											</a>
										</span>
										<x-forms.input-error :messages="$errors->get('password')" />
									</div>
								</div>
								<div class="mb-2">
									<label class="form-check" for="remember_me">
										<input class="form-check-input" id="remember_me" name="remember_me" tabindex="4" type="checkbox">
										<span class="form-check-label">{{ __('Remember me on this device') }}</span>
									</label>
								</div>
								<div class="form-footer">
									<button class="btn btn-primary w-100" tabindex="5" type="submit">
										<x-icon name="login" />
										{{ __('Login') }}
									</button>
								</div>
							</form>
						</div>
						<div class="hr-text">{{ __('or') }}</div>
						<div class="card-body">
							@if (google_login_enabled())
								<a class="mb-2 btn w-100" href="{{ route('google.redirect') }}" tabindex="6">
									<x-icon name="brand-google" />
									{{ __('Login with Google') }}
								</a>
							@endif
							<x-a class="btn w-100" :route="'login-link.request'" tabindex="6">
								<x-icon name="mail" />
								{{ __('Email me a login link') }}
							</x-a>
						</div>
					</div>
				</div>
			</div>
		</x-card-row>
	</div>
</x-layout>
