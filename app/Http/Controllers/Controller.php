<?php

namespace App\Http\Controllers;

use App\Models\EmailLog;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;

abstract class Controller extends \Illuminate\Routing\Controller
{
    use AuthorizesRequests;

    protected function emailSent(EmailLog $log, string $message): RedirectResponse
    {
        $failed = $log->failedRecipients()->count();

        return $failed === 0
            ? back()->with('status', $message)
            : back()->with('error', trans_choice('The email could not be sent to :count recipient. See Notifications for the error.|The email could not be sent to :count of :total recipients. See Notifications for the errors.', $failed, ['total' => $log->recipients()->count()]));
    }
}
