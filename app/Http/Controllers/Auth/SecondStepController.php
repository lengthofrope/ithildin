<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\PendingSecondStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Shows the second step to a user who passed the password step.
 */
class SecondStepController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     */
    public function __construct(private readonly PendingSecondStep $pendingSecondStep)
    {
    }

    /**
     * Show the second step, or send the visitor back to sign-in when no unexpired password step is pending.
     */
    public function create(): View|RedirectResponse
    {
        if ($this->pendingSecondStep->user() === null) {
            return redirect()->route('login');
        }

        return view('auth.verify');
    }
}
