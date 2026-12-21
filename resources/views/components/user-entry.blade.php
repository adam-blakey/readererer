@props(['user', 'add_route' => true, 'secondary_info' => null, 'show_setup_group' => false, 'remove_from_ensemble' => null, 'draggable' => false, 'show_seating_position' => false, 'accent_color' => null])

@php
    if ($secondary_info == null) {
        $secondary_info = $user->role_description;
    }
@endphp

<div class="p-1 nav-link d-flex lh-1 text-reset {{ $draggable ? 'cursor-grab border border-2 rounded' : '' }}">
    @if ($draggable)
        <span class="seat-handle align-self-center text-secondary pe-1" title="{{ __('Drag to move') }}">
            <x-icon name="grip-vertical" />
        </span>
    @endif
    <x-avatar :user="$user" size="sm" :$show_setup_group />
    <div class="entry-text ps-2">
        <div class="text-truncate">
            {{ $user->name }}
            @if ($draggable)
                <span class="seating-position-changed d-none" data-bs-toggle="tooltip" title="{{ __('Moved since the seating plan was last saved') }}">*</span>
            @endif
        </div>
        <div class="mt-1 small text-muted text-truncate">
            @if ($accent_color)
                <span class="badge badge-dot bg-{{ $accent_color }} me-1"></span>
            @endif
            {{ $secondary_info }}
        </div>
    </div>
    @if ($show_seating_position)
        <div class="ms-auto align-self-center">
                <span class="badge bg-secondary-lt text-decoration-line-through seating-position-original d-none" data-bs-toggle="tooltip" title="{{ __('Seat as last saved') }}"></span>
                <span class="badge bg-blue-lt seating-position" data-bs-toggle="tooltip" title="{{ __('Seat: row letter and place in the row') }}"></span>
        </div>
    @endif
    @if ($remove_from_ensemble != null)
        <div class="ms-auto align-self-center">
            @feature(\App\Features\MembershipDates::class)
                <x-membership-link :membership="$user->pivot" />
            @else
                <form method="POST" action="{{ route('ensembles.members.destroy', [$remove_from_ensemble, $user]) }}" data-confirm="{{ __('Are you sure you want to archive this record?') }}">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger btn-sm">{{ __('Remove') }}</button>
                </form>
            @endfeature
        </div>
    @endif
</div>
