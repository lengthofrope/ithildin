<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\PendingSecondStep;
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
     */
    public function __construct(private readonly PendingSecondStep $pendingSecondStep)
    {
    }

    /**
     * Show factor setup, or send the visitor back to sign-in when no unexpired password step is pending.
     */
    public function create(): View|RedirectResponse
    {
        if ($this->pendingSecondStep->user() === null) {
            return redirect()->route('login');
        }

        return view('auth.setup');
    }
}
