<?php

namespace App\Http\Controllers;

use App\Enums\EmailStatus;
use App\Models\EmailLog;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

abstract class Controller extends \Illuminate\Routing\Controller
{
    use AuthorizesRequests;

    protected function emailSent(string $message, EmailLog ...$logs): RedirectResponse
    {
        $total = collect($logs)->sum(fn (EmailLog $log) => $log->recipients()->count());
        $failed = collect($logs)->sum(fn (EmailLog $log) => $log->failedRecipients()->count());

        if ($failed === 0 && collect($logs)->contains('status', EmailStatus::Pending)) {
            return back()->with('status', trans_choice('The email is queued for :count recipient. Notifications shows when it has been sent.|The email is queued for :count recipients. Notifications shows when it has been sent.', $total));
        }

        return $failed === 0
            ? back()->with('status', $message)
            : back()->with('error', trans_choice('The email could not be sent to :count recipient. See Notifications for the error.|The email could not be sent to :count of :total recipients. See Notifications for the errors.', $failed, ['total' => $total]));
    }
}
