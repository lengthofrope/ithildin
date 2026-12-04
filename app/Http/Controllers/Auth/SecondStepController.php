<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\PendingSecondStep;
use App\Security\RecoveryCodes;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Shows the second step to a user who passed the password step.
 */
class SecondStepController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param RecoveryCodes $recoveryCodes counts the user's unused recovery codes
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly RecoveryCodes $recoveryCodes,
    ) {
    }

    /**
     * Show the second step with the number of unused recovery codes, or send the visitor back to sign-in when no unexpired password step is pending.
     */
    public function create(): View|RedirectResponse
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        return view('auth.verify', ['remainingRecoveryCodes' => $this->recoveryCodes->remaining($user)]);
    }
}
