<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class EmailChange extends Notification
{
    public function __construct(public User $user, public string $email) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $replace = [
            'app' => config('app.name'),
            'email' => $this->email,
            'count' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire'),
        ];

        $message = (new MailMessage)->greeting(__('Hello!'));

        if ($notifiable instanceof User) {
            $message->subject(config('app.name').': '.__('Email address change requested'))
                ->line(__('Someone asked to change the email address of your :app account to :email. It will only change once the link sent to that address is opened.', $replace))
                ->line(__('If you did not ask for this, change your password and tell an administrator.'));
        } else {
            $message->subject(config('app.name').': '.__('Confirm your new email address'))
                ->line(__('Use the button below to make this the email address of your :app account. The link expires in :count minutes.', $replace))
                ->action(__('Confirm email address'), URL::temporarySignedRoute('users.email.confirm', now()->addMinutes($replace['count']), ['user' => $this->user, 'email' => $this->email, 'from' => $this->user->email]))
                ->line(__('If you did not ask to change your email address, then please ignore this message.'));
        }

        return $message->salutation(__('Regards,')."\r\n\r\n".__(':app Team', ['app' => config('app.name')]));
    }
}
