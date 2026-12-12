<x-mail::message>
# {{ __('Test reminder') }}

{{ __('This test reminder was scheduled for :scheduled and sent by the scheduled reminders command at :sent.', ['scheduled' => $scheduledFor, 'sent' => $sentAt]) }}

@if($rehearsalLead || $concertLead)
{{ $rehearsalLead ? __('Automatic reminders are sent :time before each rehearsal.', ['time' => $rehearsalLead]) : __('Automatic reminders are turned off for rehearsals.') }}

{{ $concertLead ? __('Automatic reminders are sent :time before each concert.', ['time' => $concertLead]) : __('Automatic reminders are turned off for concerts.') }}
@else
{{ __('Automatic reminders are turned off, so date reminders are only sent by hand. Set a reminder time on the settings page to turn them on.') }}
@endif

{{ __('Thanks,') }}<br>
{{ config('app.name') }}
</x-mail::message>
