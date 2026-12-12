@props(['user', 'size' => null, 'show_setup_group' => false, 'tooltip' => true])

@php
	$classes = 'avatar';

	if ($size) {
	    if (in_array($size, ['xxs', 'xs', 'sm', 'md', 'lg', 'xl', 'xxl'])) {
	        $classes .= ' avatar-' . $size;
	    }
	}

	$show_group_badge = $show_setup_group && config('app.readererer_setup_groups') && $user->setup_groups->isNotEmpty();

	$tooltip_text = $user->name;

	if ($show_group_badge) {
	    $tooltip_text .= ' — ' . $user->setup_groups->pluck('label')->join(', ');
	}
@endphp

<span class="{{ $classes }}" style="background-image: url('{{ $user->image_url }}')" @if ($tooltip) data-bs-toggle="tooltip" title="{{ $tooltip_text }}" @endif>
    @if ($show_group_badge)
        <x-setup-group-badge :setup_group="$user->setup_groups->first()" size="sm" :tooltip="!$tooltip" />
    @endif
</span>
