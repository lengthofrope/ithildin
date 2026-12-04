<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * Keeps the user who passed the password step in the session, as a user id plus an expiry,
 * until the second step completes or the expiry passes.
 */
class PendingSecondStep
{
    public const string SESSION_KEY = 'login.pending';

    public const int LIFETIME_MINUTES = 10;

    /**
     * @param Session $session the current session store
     */
    public function __construct(private readonly Session $session)
    {
    }

    /**
     * Store the pending second step for the user, replacing any earlier one.
     */
    public function start(User $user): void
    {
        $this->session->put(self::SESSION_KEY, [
            'user_id' => $user->getKey(),
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
        ]);
    }
}
