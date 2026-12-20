@if (($dark = logo_dark_url()) !== null)
	<img {{ $attributes->class('hide-theme-dark') }} alt="{{ config('app.name') }}" src="{{ logo_url() }}">
	<img {{ $attributes->class('hide-theme-light') }} alt="{{ config('app.name') }}" src="{{ $dark }}">
@else
	<img {{ $attributes }} alt="{{ config('app.name') }}" src="{{ logo_url() }}">
@endif
