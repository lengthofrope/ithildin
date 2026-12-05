<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records when a signed-in user was last active, writing at most once per interval.
 */
class TrackLastActive
{
    /**
     * Minutes a recorded activity stays fresh before the next request refreshes it.
     */
    private const int INTERVAL_MINUTES = 5;

    /**
     * Set `users.last_active_at` for an authenticated request when it is empty or older than the interval.
     *
     * @param Closure(Request): Response $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && $this->isStale($user)) {
            $now = now();
            User::query()->whereKey($user->getKey())->toBase()->update(['last_active_at' => $now]);
            $user->last_active_at = $now;
            $user->syncOriginalAttribute('last_active_at');
        }

        return $next($request);
    }

    /**
     * Whether the recorded activity is missing or older than the interval.
     */
    private function isStale(User $user): bool
    {
        return $user->last_active_at === null
            || $user->last_active_at->lte(now()->subMinutes(self::INTERVAL_MINUTES));
    }
}
