<?php

namespace App\Security;

use App\Models\User;

/**
 * Knows which second factors a user has confirmed; the one place that decides whether
 * the password step must be followed by a second step.
 */
class SecondFactors
{
    /**
     * Tell whether the user has at least one confirmed second factor.
     */
    public function hasConfirmed(User $user): bool
    {
        return $user->totp_confirmed_at !== null;
    }
}
