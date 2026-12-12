<x-mail::message>
# {{ __('Attendance changed') }}

{{ __('These replies for :ensemble changed after the attendance list was sent for', ['ensemble' => markdown_escape($ensemble->name)]) }} **{{ markdown_escape($termDate->full_name) }}**:

@foreach($changes as $change)
- **{{ markdown_escape($change['name']) }}:** {{ __(':to (was :from)', ['to' => $change['to'], 'from' => $change['from']]) }}
@endforeach

{{ __('Thanks,') }}<br>
{{ config('app.name') }}
</x-mail::message>
