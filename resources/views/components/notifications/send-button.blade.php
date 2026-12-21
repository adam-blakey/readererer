@props(['termDate', 'mailable', 'route', 'icon', 'class' => 'bg-info text-info-fg'])

@php
	$times_sent = $termDate->timesSent($mailable);
	$label = match ($mailable) {
		\App\Mail\AttendanceListMail::class => $times_sent ? __('Resend attendance list (:count previous)', ['count' => $times_sent]) : __('Send attendance list'),
		\App\Mail\SetupReminderMail::class => $times_sent ? __('Resend setup reminder (:count previous)', ['count' => $times_sent]) : __('Send setup reminder'),
		\App\Mail\VanDriverReminderMail::class => $times_sent ? __('Resend van driver reminder (:count previous)', ['count' => $times_sent]) : __('Send van driver reminder'),
	};
	$previews = ! config('app.readererer_email_previews') ? collect() : collect($mailable === \App\Mail\AttendanceListMail::class
			? $termDate->notifiedEnsembles()->map(fn ($ensemble) => ['ensemble_id' => $ensemble->id])
			: [null])
		->map(fn ($args) => [
			'mailable' => (new \App\Models\EmailLog(['mailable_class' => $mailable, 'mailable_args' => $args]))->setRelation('termDate', $termDate)->resendableMailable(),
			'url' => route('term-dates.email-preview', ['termDate' => $termDate, 'mailable' => array_search($mailable, \App\Http\Controllers\TermDateNotificationController::PREVIEWS, true), 'ensemble' => $args['ensemble_id'] ?? null]),
		])
		->filter(fn ($preview) => $preview['mailable'] !== null);
	$modal_id = 'modal-preview-'.Str::kebab(class_basename($mailable)).'-'.$termDate->id;
@endphp

<form method="POST" action="{{ route($route, $termDate) }}">
	@csrf
	@if ($previews->isNotEmpty())
		<button type="button" class="btn btn-sm {{ $class }}" data-bs-toggle="modal" data-bs-target="#{{ $modal_id }}">
			<x-icon name="{{ $icon }}" />
			{{ $label }}
		</button>
		<div class="modal modal-blur fade" id="{{ $modal_id }}" tabindex="-1" role="dialog" aria-labelledby="{{ $modal_id }}-title" aria-hidden="true">
			<div class="modal-dialog modal-lg modal-dialog-centered" role="document">
				<div class="modal-content">
					<div class="modal-header">
						<h4 class="modal-title" id="{{ $modal_id }}-title">{{ $previews->count() === 1 ? $previews->first()['mailable']->envelope()->subject : $label }}</h4>
						<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
					</div>
					@foreach ($previews as $preview)
						<div class="modal-body p-0">
							@if ($previews->count() > 1)
								<h5 class="px-3 pt-3">{{ $preview['mailable']->envelope()->subject }}</h5>
							@endif
							<div class="ratio ratio-4x3">
								<iframe sandbox data-email-preview="{{ $preview['url'] }}" title="{{ $preview['mailable']->envelope()->subject }}"></iframe>
							</div>
						</div>
					@endforeach
					<div class="modal-footer">
						<button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
						<button type="submit" class="btn btn-primary" {{ loading_text(__('Sending…')) }}>
							<x-icon name="send" />
							{{ __('Send') }}
						</button>
					</div>
				</div>
			</div>
		</div>
	@else
		<button type="submit" class="btn btn-sm {{ $class }}" {{ loading_text(__('Sending…')) }}>
			<x-icon name="{{ $icon }}" />
			{{ $label }}
		</button>
	@endif
</form>
