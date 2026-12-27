<?php

namespace App\Notifications;

use App\Features\QueuedEmails;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class EmailChange extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    /** The address when the change was requested, as a queued notification reloads the user. */
    public ?string $from;

    public function __construct(public User $user, public string $email, public bool $changed = false)
    {
        $this->from = $user->email;
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /** @return array<string, string> */
    public function viaConnections(): array
    {
        return ['mail' => QueuedEmails::connection()];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $replace = [
            'app' => config('app.name'),
            'email' => $this->email,
            'count' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
        ];

        $message = (new MailMessage)->greeting(__('Hello!'));

        if ($this->changed) {
            $message->subject(config('app.name').': '.__('Email address changed'))
                ->line(blank($this->email)
                    ? __('A moderator or administrator removed the email address from your :app account.', $replace)
                    : __('A moderator or administrator changed the email address of your :app account to :email.', $replace))
                ->line(__('If you did not expect this, tell an administrator.'));
        } elseif ($notifiable instanceof User) {
            $message->subject(config('app.name').': '.__('Email address change requested'))
                ->line(__('Someone asked to change the email address of your :app account to :email. It will only change once the link sent to that address is opened.', $replace))
                ->line(__('If you did not ask for this, change your password and tell an administrator.'));
        } else {
            $message->subject(config('app.name').': '.__('Confirm your new email address'))
                ->line(__('Use the button below to make this the email address of your :app account. The link expires in :count minutes.', $replace))
                ->action(__('Confirm email address'), URL::temporarySignedRoute('users.email.confirm', now()->addMinutes($replace['count']), ['user' => $this->user, 'email' => $this->email, 'from' => $this->from]))
                ->line(__('If you did not ask to change your email address, then please ignore this message.'));
        }

        return $message->salutation(__('Regards,')."\r\n\r\n".__(':app Team', ['app' => config('app.name')]));
    }
}
