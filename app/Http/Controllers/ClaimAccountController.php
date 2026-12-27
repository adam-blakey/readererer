<?php

namespace App\Http\Controllers;

use App\Enums\EmailLinkType;
use App\Enums\UserRole;
use App\Models\User;
use App\Rules\UniqueEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\View\View;

class ClaimAccountController extends Controller
{
    public function index(Request $request): View
    {
        return view('claim-account.index', [
            'page_name' => __('Set up your own account'),
            'users' => User::whereHas('ensembles', fn ($query) => $query->whereKey($request->user()->ensembles->modelKeys()))
                ->where('role', '!=', UserRole::Ensemble)
                ->with('ensembles')
                ->search($request->query('search'), ['first_name', 'last_name'])
                ->autosort()
                ->get(),
        ]);
    }

    public function store(Request $request, User $user): RedirectResponse
    {
        if (blank($user->email)) {
            $email = $request->validate(['email' => ['required', 'email', 'max:255', new UniqueEmail]]);
            // Nobody has checked a typed address, so an admin decides whether its owner may see the member's personal details.
            $user->forceFill($email + ['details_locked' => true])->save();
            Log::info('Claim account email address added', ['user_id' => $user->id]);
        }

        $status = EmailLinkType::LoginLink->send($user->email);

        if ($status !== Password::RESET_LINK_SENT) {
            Log::warning('Claim account login link not sent', ['user_id' => $user->id, 'status' => $status]);

            // Kept, a mistyped address could not be corrected on this page.
            if ($user->wasChanged('email')) {
                $user->forceFill(['email' => null, 'details_locked' => false])->save();
            }

            return back()->withErrors(['claim' => __('The login link could not be sent. Please wait a minute and try again.')]);
        }

        $user->forceFill(['must_change_password' => true])->save();
        Log::info('Claim account login link sent', ['user_id' => $user->id]);

        return back()->with('status', __('A login link has been emailed to :name. Open it to log in and choose a password.', ['name' => $user->name]));
    }
}
