<?php

namespace App\Http\Controllers\Auth;

use App\Enums\EmailLinkType;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetLinkController extends Controller
{
    public function create(): View
    {
        return view('auth.forgot-password', [
            'page_name' => __('Forgot password'),
        ]);
    }

    /** @throws ValidationException */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
        ]);

        $status = EmailLinkType::ResetPassword->send($request->email);

        if ($status !== Password::RESET_LINK_SENT) {
            Log::warning('Password reset link not sent', ['status' => $status]);
        }

        return back()->with('status', __('If :email belongs to an account, a password reset link has been sent to it.', ['email' => $request->email]));
    }
}
