@props(['user'])

@php($ending = $user->ensembles->reject(fn ($ensemble) => $ensemble->pivot->isUpcoming()))

<div class="modal modal-blur fade" id="modal-archive-user-{{ $user->id }}" tabindex="-1" role="dialog" aria-labelledby="modal-archive-user-{{ $user->id }}-title" aria-hidden="true">
	<div class="modal-dialog modal-dialog-centered" role="document">
		<form action="{{ route('users.destroy', $user) }}" class="modal-content" method="POST">
			@csrf
			@method('DELETE')
			<div class="modal-header">
				<h4 class="modal-title" id="modal-archive-user-{{ $user->id }}-title">{{ __('Archive :name', ['name' => $user->name]) }}</h4>
				<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
			</div>
			<div class="modal-body">
				<p>{{ __('They will be hidden from lists, polls and registers and can no longer log in. Their replies are kept.') }}</p>
				@if ($ending->isNotEmpty())
					<p class="mb-2">{{ __('Today becomes the last day of their membership of:') }}</p>
					<ul class="mb-0">
						@foreach ($ending as $ensemble)
							<li>{{ $ensemble->name }} <span class="text-secondary">({{ $ensemble->pivot->dates_label }})</span></li>
						@endforeach
					</ul>
				@endif
			</div>
			<div class="modal-footer">
				<button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
				<button class="btn btn-danger ms-auto" type="submit">{{ __('Archive') }}</button>
			</div>
		</form>
	</div>
</div>
