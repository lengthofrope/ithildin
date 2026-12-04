<?php

namespace App\Security;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Str;

/**
 * Counts failed password steps per IP address and per username, each within its own window.
 */
class LoginThrottle
{
    public const int DECAY_SECONDS = 60;

    /**
     * @param RateLimiter $limiter the cache-backed counter store
     */
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    /**
     * Count a failed attempt for both the IP address and the username.
     */
    public function recordFailure(string $username, string $ip): void
    {
        $this->limiter->hit($this->ipKey($ip), self::DECAY_SECONDS);
        $this->limiter->hit($this->usernameKey($username), self::DECAY_SECONDS);
    }

    /**
     * Return the failed attempts from the IP address within the current window.
     */
    public function ipFailures(string $ip): int
    {
        return $this->limiter->attempts($this->ipKey($ip));
    }

    /**
     * Return the failed attempts for the username within the current window.
     */
    public function usernameFailures(string $username): int
    {
        return $this->limiter->attempts($this->usernameKey($username));
    }

    /**
     * Build the counter key for an IP address.
     */
    private function ipKey(string $ip): string
    {
        return 'login:ip:'.$ip;
    }

    /**
     * Build the counter key for a username, ignoring surrounding spaces and letter case.
     */
    private function usernameKey(string $username): string
    {
        return 'login:username:'.Str::lower(trim($username));
    }
}
