<?php

namespace App\Jobs;

use App\Contracts\EmailSender;
use App\Enums\EmailStatus;
use App\Models\EmailRecipient;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Throwable;

/** Sends one recipient's copy of a logged email. It is tried once: a failure shows on the log, from which it can be resent. */
class SendEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public EmailRecipient $recipient, public Mailable $mailable) {}

    public function handle(EmailSender $sender): void
    {
        $viewUuid = (string) Str::uuid();
        // Not the recipient's account: a setup group's mailing list has none, and erasing someone clears the address here.
        $user = (new User)->forceFill(['id' => $this->recipient->user_id, 'first_name' => $this->recipient->name, 'email' => $this->recipient->email]);

        try {
            $snapshot = (clone $this->mailable)->render();

            View::share('viewOnlineUrl', route('emails.show', $viewUuid));
            $sender->send($user, $this->mailable);

            if (! Storage::disk('local')->put(EmailRecipient::snapshotPath($viewUuid), $snapshot)) {
                $viewUuid = null;
            }
        } catch (Throwable $exception) {
            $this->fail($exception);

            return;
        } finally {
            View::share('viewOnlineUrl', null);
        }

        $this->recipient->update(['status' => EmailStatus::Sent, 'view_uuid' => $viewUuid]);
        $this->recipient->emailLog->finishSending();
    }

    /** Also called when the worker was killed, which may have been after the email was sent. */
    public function failed(?Throwable $exception): void
    {
        if ($this->recipient->status !== EmailStatus::Pending) {
            $this->recipient->emailLog->finishSending();

            return;
        }

        $error = redact_personal_data((string) $exception?->getMessage());

        Log::warning('Failed to send notification email to a recipient.', [
            'email_log_id' => $this->recipient->email_log_id,
            'mailable' => $this->mailable::class,
            'user_id' => $this->recipient->user_id,
            'error' => $error,
        ]);

        $this->recipient->update(['status' => EmailStatus::Failed, 'error_message' => $error]);
        $this->recipient->emailLog->finishSending();
    }
}
