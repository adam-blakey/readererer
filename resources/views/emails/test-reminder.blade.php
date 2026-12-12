<x-mail::message>
# {{ __('Test reminder') }}

{{ __('This test reminder was scheduled for :scheduled and sent by the scheduled reminders command at :sent.', ['scheduled' => $scheduledFor, 'sent' => $sentAt]) }}

@if($reminderMinutes > 0)
{{ trans_choice('Automatic reminders are sent :count minute before each date.|Automatic reminders are sent :count minutes before each date.', $reminderMinutes) }}
@else
{{ __('Automatic reminders are turned off, so date reminders are only sent by hand. Set a reminder time on the settings page to turn them on.') }}
@endif

{{ __('Thanks,') }}<br>
{{ config('app.name') }}
</x-mail::message>
