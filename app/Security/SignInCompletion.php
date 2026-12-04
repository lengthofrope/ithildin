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
     * @param TrustedDevices $trustedDevices remembers the device when the user trusts it
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly Session $session,
        private readonly TrustedDevices $trustedDevices,
    ) {
    }

    /**
     * Log the user in, in a fresh session without a pending second step that could later be completed
     * for someone else; when the user trusts the current device, it skips the second step from now on.
     */
    public function complete(User $user, bool $trustDevice = false): void
    {
        $this->pendingSecondStep->clear();
        $this->session->regenerate();
        Auth::login($user);

        if ($trustDevice) {
            $this->trustedDevices->trust($user);
        }
    }
}
