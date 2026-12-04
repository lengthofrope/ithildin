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

    /**
     * Remove the pending second step, if any.
     */
    public function clear(): void
    {
        $this->session->forget(self::SESSION_KEY);
    }

    /**
     * Return the user of the pending second step, or null when there is none or it has expired;
     * an expired pending second step is removed.
     */
    public function user(): ?User
    {
        $pending = $this->session->get(self::SESSION_KEY);

        if (! is_array($pending)) {
            return null;
        }

        if (now()->getTimestamp() > $pending['expires_at']) {
            $this->clear();

            return null;
        }

        return User::find($pending['user_id']);
    }
}
