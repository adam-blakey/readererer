@props(['term_date', 'ensembles' => null])

<div class="ps-2">
    @if($term_date == null)
        <div class="text-muted">{{ __('Nothing found.') }}</div>
    @else
        @php
            $linked_ensembles = collect($ensembles ?? [])
                ->filter()
                ->filter(fn ($ensemble) => $term_date->appliesToEnsemble($ensemble))
                ->values();

            $name_the_ensemble = $linked_ensembles->count() > 1;
            $can_take_registers = Gate::allows('viewAny', App\Models\RegisterEntry::class);
        @endphp
        <div><x-term-date-link :$term_date>{{ $term_date->display_name }}</x-term-date-link></div>
        @if ($term_date->custom_name)
            <div>{{ $term_date->schedule_label }}</div>
        @endif
        <div><x-icon name="map-pin" /> <x-location-link :location="$term_date->inferred_location" /></div>
        <div class="mt-1 small text-muted">{{ $term_date->relative_label }}</div>
        @if ($linked_ensembles->isNotEmpty())
            <div class="mt-2 btn-list">
                @foreach ($linked_ensembles as $ensemble)
                    @php
                        $suffix = $name_the_ensemble ? ': ' . $ensemble->short_label : '';
                    @endphp
                    <x-a class="btn btn-sm" href="{{ route('attendance.poll.show', ['ensemble' => $ensemble, 'term' => $term_date->term]) }}#date-{{ $term_date->id }}">
                        <x-icon name="square-check" />
                        {{ __('Poll') . $suffix }}
                    </x-a>
                    @if ($can_take_registers)
                        <x-a class="btn btn-sm" href="{{ route('attendance.register.show', ['ensemble' => $ensemble, 'termDate' => $term_date]) }}">
                            <x-icon name="list-check" />
                            {{ __('Register') . $suffix }}
                        </x-a>
                    @endif
                @endforeach
            </div>
        @endif
    @endif
</div>
