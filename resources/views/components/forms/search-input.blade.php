@props(['name' => 'search', 'placeholder' => __('Search…')])

<div class="input-icon">
	<span class="input-icon-addon">
		<x-icon name="search" />
	</span>
	<input {{ $attributes->merge(['class' => 'form-control']) }} aria-label="{{ __('Search') }}" name="{{ $name }}" placeholder="{{ $placeholder }}" type="search" value="{{ request()->query($name) }}">
</div>
<button class="visually-hidden" type="submit">{{ __('Search') }}</button>
