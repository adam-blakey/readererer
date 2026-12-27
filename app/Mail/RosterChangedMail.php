<?php

namespace App\Mail;

use App\Models\TermDate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

class RosterChangedMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection<int, array{termDate: TermDate, changes: array<int, string>}>  $dates  Each date and human-readable descriptions of what changed.
     */
    public function __construct(public Collection $dates) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->dates->count() === 1
                ? __('Setup group / van driver changed — :name', ['name' => $this->dates->first()['termDate']->full_name])
                : __('Setup group / van driver changed for :count dates', ['count' => $this->dates->count()]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.roster-changed',
            with: [
                'dates' => $this->dates,
            ],
        );
    }
}
