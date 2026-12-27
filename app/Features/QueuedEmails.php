<?php

namespace App\Features;

use App\Models\User;
use App\Support\FeatureFlag;
use Laravel\Pennant\Feature;

class QueuedEmails extends FeatureFlag
{
    public function title(): string
    {
        return __('Queued emails');
    }

    public function description(): string
    {
        return __('Sends emails in the background, usually within a few seconds, instead of making the page wait for the mail server. It needs the cron job that runs the scheduler, and applies to the whole site, so limiting it to roles or ensembles has no effect.');
    }

    /** Guests and scheduled commands send emails too, so roles and ensembles cannot apply. */
    public function resolve(?User $user): bool
    {
        return static::released();
    }

    public static function connection(): string
    {
        return Feature::active(self::class) ? config('queue.default') : 'sync';
    }
}
