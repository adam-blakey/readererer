<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorController extends Controller
{
    public function edit(Request $request, Google2FA $google2fa): View
    {
        $user = $request->user();
        $secret = null;
        $qr_code = null;

        if (! $user->hasTwoFactor()) {
            $secret = $request->session()->get('two_factor.setup_secret') ?? $google2fa->generateSecretKey(32);
            $request->session()->put('two_factor.setup_secret', $secret);
            $url = $google2fa->getQRCodeUrl(config('app.name'), $user->email ?: $user->username, $secret);
            $qr_code = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($url);
        }

        return view('auth.two-factor', [
            'page_name' => __('Two-factor authentication'),
            'enabled' => $user->hasTwoFactor(),
            'secret' => $secret,
            'qr_code' => $qr_code,
            'recovery_codes' => $request->session()->get('two_factor.recovery_codes'),
        ]);
    }

    public function store(Request $request, Google2FA $google2fa): RedirectResponse
    {
        $request->validate(['password' => ['required', 'current_password'], 'code' => ['required', 'string']]);
        $secret = $request->session()->get('two_factor.setup_secret');

        $timestep = $secret ? $google2fa->verifyKeyNewer($secret, preg_replace('/\s+/', '', $request->code), 0) : false;

        if ($timestep === false) {
            throw ValidationException::withMessages(['code' => __('The code is incorrect.')]);
        }

        $recovery_codes = collect(range(1, 8))->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))->all();

        $request->user()->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_last_timestep' => $timestep,
            'two_factor_recovery_codes' => $recovery_codes,
        ])->save();

        $request->user()->endSessions($request->session()->getId());
        $request->session()->forget('two_factor.setup_secret');
        Log::notice('Two-factor authentication turned on', ['user_id' => $request->user()->id]);

        return to_route('two-factor.edit')
            ->with('status', __('Two-factor authentication is on.'))
            ->with('two_factor.recovery_codes', $recovery_codes);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string']]);

        if (! $request->user()->verifyTwoFactorCode($request->code)) {
            Log::warning('Two-factor code was incorrect when turning it off', ['user_id' => $request->user()->id]);

            throw ValidationException::withMessages(['code' => __('The code is incorrect.')]);
        }

        $request->user()->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null])->save();
        Log::notice('Two-factor authentication turned off', ['user_id' => $request->user()->id]);

        return to_route('two-factor.edit')->with('status', __('Two-factor authentication is off.'));
    }

    public function challenge(Request $request): View|RedirectResponse
    {
        if (! $request->session()->get('two_factor.pending')) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        return view('auth.two-factor-challenge', ['page_name' => __('Two-factor authentication')]);
    }

    public function verify(Request $request): RedirectResponse
    {
        if (! $request->session()->get('two_factor.pending')) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        $request->validate(['code' => ['required', 'string']]);

        if (! $request->user()->verifyTwoFactorCode($request->code)) {
            Log::warning('Two-factor code was incorrect', ['user_id' => $request->user()->id]);

            throw ValidationException::withMessages(['code' => __('The code is incorrect.')]);
        }

        $request->session()->forget('two_factor.pending');
        Log::info('Two-factor challenge passed', ['user_id' => $request->user()->id]);
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
