<?php

namespace App\Enums;

enum EmailStatus: int
{
    case Pending = 0;
    case Sent = 1;
    case Failed = 2;

    public function label(): string
    {
        return match ($this) {
            self::Pending => __('Pending'),
            self::Sent => __('Sent'),
            self::Failed => __('Failed'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Pending => __('This email is waiting to be sent'),
            self::Sent => __('This email was sent'),
            self::Failed => __('This email failed to send'),
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Pending => 'clock',
            self::Sent => 'check',
            self::Failed => 'alert-square',
        };
    }
}
