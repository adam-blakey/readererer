@props(['url', 'name', 'title', 'text'])

@php($webcal = preg_replace('/^https?:/', 'webcal:', $url))

<div class="d-flex flex-wrap align-items-center gap-2">
	<x-icon name="calendar-plus" />
	<div class="flex-fill">
		<h4 class="alert-title">{{ $title }}</h4>
		<div class="text-secondary">{{ $text }}</div>
		<div class="btn-list mt-2">
			<a class="btn" href="https://calendar.google.com/calendar/render?cid={{ urlencode($webcal) }}" target="_blank" rel="noopener"><x-icon name="brand-google" />{{ __('Google Calendar') }}</a>
			<a class="btn" href="{{ $webcal }}"><x-icon name="brand-apple" />{{ __('Apple Calendar') }}</a>
			<a class="btn" href="https://outlook.live.com/calendar/0/addfromweb?url={{ urlencode($url) }}&name={{ urlencode($name) }}" target="_blank" rel="noopener"><x-icon name="brand-windows" />{{ __('Outlook.com') }}</a>
			<a class="btn" href="https://outlook.office.com/calendar/0/addfromweb?url={{ urlencode($url) }}&name={{ urlencode($name) }}" target="_blank" rel="noopener"><x-icon name="brand-windows" />{{ __('Outlook (work or school)') }}</a>
		</div>
		<label class="form-label text-secondary mt-2 mb-1" for="calendar-feed-url">{{ __('Or copy this link into your calendar app. Keep it to yourself: anyone with it can see these dates.') }}</label>
		<input class="form-control" id="calendar-feed-url" type="text" readonly value="{{ $url }}">
	</div>
</div>
