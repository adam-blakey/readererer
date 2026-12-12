<?php

namespace App\Mail;

use Carbon\CarbonInterval;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class TestReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Carbon $scheduledFor) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('Test reminder'));
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.test-reminder', with: [
            'scheduledFor' => $this->scheduledFor->format('j F Y, '.time_format()),
            'sentAt' => now()->format('j F Y, '.time_format()),
            'rehearsalLead' => $this->lead((int) config('app.readererer_reminder_minutes')),
            'concertLead' => $this->lead((int) (config('app.readererer_concert_reminder_minutes') ?: config('app.readererer_reminder_minutes'))),
        ]);
    }

    private function lead(int $minutes): ?string
    {
        return $minutes > 0 ? CarbonInterval::minutes($minutes)->cascade()->forHumans() : null;
    }
}
