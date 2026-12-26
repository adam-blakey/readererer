@props(['title', 'problems'])

<div class="alert alert-warning" role="alert">
	<div class="d-flex flex-wrap align-items-center gap-2">
		<x-icon name="armchair" />
		<div class="flex-fill">
			<h4 class="alert-title">{{ $title }}</h4>
			<ul class="text-secondary mb-0">
				@foreach ($problems['clashes'] as $seat => $members)
					<li>{{ __('Seat :seat is shared by :names.', ['seat' => $seat, 'names' => $members->pluck('name')->join(', ', ' '.__('and').' ')]) }}</li>
				@endforeach
				@if ($problems['gaps']->isNotEmpty())
					<li>{{ __('Nobody is in :seats.', ['seats' => $problems['gaps']->join(', ')]) }}</li>
				@endif
			</ul>
		</div>
		{{ $slot }}
	</div>
</div>
