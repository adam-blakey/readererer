<x-mail::message>
# {{ __('Setup group / van driver changed') }}

{{ trans_choice('The setup arrangements for the following date have changed:|The setup arrangements for the following dates have changed:', $dates->count()) }}

@foreach($dates as ['termDate' => $termDate, 'changes' => $changes])
**{{ markdown_escape($termDate->full_name) }}**

@if($termDate->is_concert)
{{ __('This is a concert for') }} **{{ markdown_escape($termDate->concert_ensemble_names) }}**.
@else
{{ __('This is a rehearsal.') }}
@endif

@foreach($changes as $change)
- {{ $change }}
@endforeach

@endforeach
{{ trans_choice('If this affects you, please double-check your plans for this date.|If this affects you, please double-check your plans for these dates.', $dates->count()) }}

{{ __('Thanks,') }}<br>
{{ config('app.name') }}
</x-mail::message>
