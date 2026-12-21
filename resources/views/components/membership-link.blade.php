@props(['membership'])

@if ($membership->ends_on || $membership->isUpcoming())
	<x-a class="btn btn-sm" href="{{ route('memberships.edit', $membership->id) }}">{{ __('Edit dates') }}</x-a>
@else
	<x-a class="btn btn-outline-danger btn-sm" href="{{ route('memberships.edit', [$membership->id, 'end' => 1]) }}">{{ __('End membership') }}</x-a>
@endif
