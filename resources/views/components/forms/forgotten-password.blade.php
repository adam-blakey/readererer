@if (auth()->user()->email)
	<a href="{{ route('password.request') }}">{{ __('Forgotten it? Email yourself a reset link') }}</a>
@else
	{{ __('Forgotten it? Ask an admin to set a new one.') }}
@endif
