<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;

/**
 * Ends the sign-in for a user who passed every required step: the pending second step is removed,
 * the session is renewed and the user is logged in.
 */
class SignInCompletion
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param Session $session the current session store
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly Session $session,
    ) {
    }

    /**
     * Log the user in, in a fresh session without a pending second step that could later be completed
     * for someone else.
     */
    public function complete(User $user): void
    {
        $this->pendingSecondStep->clear();
        $this->session->regenerate();
        Auth::login($user);
    }
}
