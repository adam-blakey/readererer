<?php

namespace App\Mail;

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
            'reminderMinutes' => (int) config('app.readererer_reminder_minutes'),
        ]);
    }
}
