@props(['setting'])

@if (Gate::allows('edit.settings') && app(App\Settings\GeneralSettings::class)->{$setting} !== null)
	<div class="mt-1">
		<button class="btn btn-link btn-sm p-0" form="settings-reset" formaction="{{ route('settings.reset', $setting) }}" type="submit">{{ __('Reset to default') }}</button>
	</div>
@endif
