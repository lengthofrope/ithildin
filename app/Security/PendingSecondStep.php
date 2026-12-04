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
     *
     * @param bool $setupRequired whether the user must set up a second factor before the second step
     */
    public function start(User $user, bool $setupRequired = false): void
    {
        $this->session->put(self::SESSION_KEY, [
            'user_id' => $user->getKey(),
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES)->getTimestamp(),
            'setup_required' => $setupRequired,
        ]);
    }

    /**
     * Tell whether the pending second step was started for a user who must set up a second factor first;
     * false when there is no unexpired pending second step.
     */
    public function setupRequired(): bool
    {
        if ($this->user() === null) {
            return false;
        }

        return (bool) ($this->session->get(self::SESSION_KEY)['setup_required'] ?? false);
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

        if (! isset($pending['user_id'], $pending['expires_at'])) {
            $this->clear();

            return null;
        }

        if (now()->getTimestamp() > $pending['expires_at']) {
            $this->clear();

            return null;
        }

        return User::find($pending['user_id']);
    }
}
