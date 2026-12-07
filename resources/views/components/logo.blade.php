@if (filled(config('app.readererer_logo')))
	<img {{ $attributes }} alt="{{ config('app.name') }}" src="{{ logo_url() }}">
@else
	<img {{ $attributes->class('hide-theme-dark') }} alt="{{ config('app.name') }}" src="{{ logo_url() }}">
	<img {{ $attributes->class('hide-theme-light') }} alt="{{ config('app.name') }}" src="{{ Vite::asset('resources/images/readererer-long-logo-dark.svg') }}">
@endif
