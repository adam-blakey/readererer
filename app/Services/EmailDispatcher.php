<?php

namespace App\Services;

use App\Enums\EmailStatus;
use App\Features\QueuedEmails;
use App\Jobs\SendEmail;
use App\Models\EmailLog;
use App\Models\TermDate;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EmailDispatcher
{
    /**
     * Queue a mailable to each recipient and record it in an EmailLog, which
     * stays pending until every copy is sent or has failed. The factory builds
     * one mailable per recipient so addresses don't accumulate.
     * Nothing is sent, and null returned, for a date whose ensembles get no emails.
     *
     * @param  Collection<int, User>  $recipients
     * @param  callable(?User=): Mailable  $mailableFactory  given the recipient, or null for the sample that names the log
     * @param  array|null  $mailableArgs  what EmailLog::resendableMailable() needs beyond the date, such as the ensemble
     */
    public function send(?TermDate $termDate, Collection $recipients, callable $mailableFactory, ?array $mailableArgs = null): ?EmailLog
    {
        if ($termDate?->sendsNoEmails()) {
            Log::info('Notification email not sent because its date is only for hidden ensembles.', ['term_date_id' => $termDate->id]);

            return null;
        }

        $sample = $mailableFactory();

        $log = DB::transaction(function () use ($termDate, $recipients, $mailableFactory, $mailableArgs, $sample) {
            $log = EmailLog::create([
                'term_date_id' => $termDate?->id,
                'mailable_class' => $sample::class,
                'mailable_args' => $mailableArgs,
                'subject' => $sample->envelope()->subject,
                'status' => EmailStatus::Pending,
            ]);

            Log::info('Sending notification email.', [
                'email_log_id' => $log->id,
                'mailable' => $sample::class,
                'subject' => $log->subject,
                'term_date_id' => $termDate?->id,
                'recipient_count' => $recipients->count(),
            ]);

            foreach ($recipients as $recipient) {
                $row = $log->recipients()->create([
                    'user_id' => $recipient->id,
                    'name' => $recipient->name,
                    'email' => $recipient->email,
                    'status' => EmailStatus::Pending,
                ]);

                SendEmail::dispatch($row, $mailableFactory($recipient))->onConnection(QueuedEmails::connection());
            }

            return $log;
        });

        return $log->refresh();
    }
}
