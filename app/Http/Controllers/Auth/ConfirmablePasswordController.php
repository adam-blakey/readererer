<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ConfirmPasswordForSensitiveChanges;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ConfirmablePasswordController extends Controller
{
    public function show(): View
    {
        return view('auth.confirm-password', ['page_name' => __('Confirm password')]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! Auth::guard('web')->getProvider()->validateCredentials($request->user(), ['password' => $request->password])) {
            Log::warning('Password confirmation failed');
            throw ValidationException::withMessages([
                'password' => __('auth.password'),
            ]);
        }

        $request->session()->put('auth.password_confirmed_at', time());
        $request->session()->flashInput($request->session()->get('password_confirm.input', []));
        ConfirmPasswordForSensitiveChanges::forgetPending($request);

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
