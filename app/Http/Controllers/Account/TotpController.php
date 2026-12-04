<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Security\TotpFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Lets a signed-in user set up, confirm and reset TOTP under Account › Security.
 */
class TotpController extends Controller
{
    /**
     * @param TotpFactor $totp sets up and confirms the TOTP secret
     */
    public function __construct(private readonly TotpFactor $totp)
    {
    }

    /**
     * Show TOTP setup: the unconfirmed secret and its authenticator link, or that TOTP is confirmed.
     */
    public function show(Request $request): View
    {
        $user = $request->user();
        $secret = $this->totp->unconfirmedSecret($user);

        return view('account.totp', [
            'confirmed' => $user->totp_confirmed_at !== null,
            'secret' => $secret,
            'provisioningUri' => $secret === null ? null : $this->totp->provisioningUri($user, $secret),
        ]);
    }

    /**
     * Start TOTP setup with a new secret, which also resets confirmed TOTP until a new code is confirmed.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->totp->setUp($request->user());

        return redirect()->route('account.totp.show');
    }

    /**
     * Confirm the secret with a code from the authenticator app.
     *
     * @throws ValidationException when the code is not valid for the secret
     */
    public function confirm(Request $request): RedirectResponse
    {
        $validated = $request->validate(['code' => ['required', 'string']]);

        if (! $this->totp->confirm($request->user(), $validated['code'])) {
            throw ValidationException::withMessages(['code' => __('The code is not valid.')]);
        }

        return redirect()->route('account.totp.show')->with('status', 'totp-confirmed');
    }
}
