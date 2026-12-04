<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\PendingSecondStep;
use App\Security\TotpFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Shows the forced factor setup to a global admin who passed the password step without a confirmed factor;
 * RedirectPendingSignIn sends everyone else with a pending step to the second step.
 */
class FactorSetupController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param TotpFactor $totp knows the unconfirmed TOTP secret and its authenticator link
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly TotpFactor $totp,
    ) {
    }

    /**
     * Show factor setup with the unconfirmed TOTP secret, if any, or send the visitor back to sign-in
     * when no unexpired password step is pending.
     */
    public function create(): View|RedirectResponse
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $secret = $this->totp->unconfirmedSecret($user);

        return view('auth.setup', [
            'secret' => $secret,
            'provisioningUri' => $secret === null ? null : $this->totp->provisioningUri($user, $secret),
        ]);
    }
}
