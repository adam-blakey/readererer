<div class="d-flex flex-wrap align-items-center gap-2" data-install-app-notice>
	<x-icon name="device-mobile" />
	<div class="flex-fill">
		<h4 class="alert-title">{{ __('Install the app') }}</h4>
		<div class="text-secondary">{{ __('Install :app on your phone or computer to open it from your home screen or desktop, like any other app.', ['app' => config('app.name')]) }}</div>
		<div class="text-secondary" data-install-app-ios hidden>{{ __('To install, tap Share then Add to Home Screen.') }}</div>
	</div>
	<button class="btn btn-primary" data-install-app hidden type="button">{{ __('Install app') }}</button>
</div>
