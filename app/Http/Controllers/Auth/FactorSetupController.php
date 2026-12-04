<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Shows the forced factor setup to a global admin who passed the password step without a confirmed factor.
 */
class FactorSetupController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param SecondFactors $factors tells whether the user has confirmed a second factor
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly SecondFactors $factors,
    ) {
    }

    /**
     * Show factor setup, send the visitor to sign-in without an unexpired pending password step,
     * or to the second step once a factor is confirmed.
     */
    public function create(): View|RedirectResponse
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        if (! $this->pendingSecondStep->setupRequired() || $this->factors->hasConfirmed($user)) {
            return redirect()->route('login.verify');
        }

        return view('auth.setup');
    }
}
