<?php

namespace App\Security;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Counts failed sign-in attempts (password steps and second steps) per IP address and per username, each
 * within its own window, and locks the IP address or username out once it reaches the failure limit.
 */
class LoginThrottle
{
    public const int DECAY_SECONDS = 60;

    public const int MAX_FAILURES = 5;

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
        foreach ([$this->ipKey($ip), $this->usernameKey($username)] as $key) {
            if ($this->limiter->hit($key, self::DECAY_SECONDS) >= self::MAX_FAILURES) {
                $this->limiter->hit($this->lockoutKey($key), $this->lockoutSeconds());
            }
        }
    }

    /**
     * Tell whether the IP address or the username is locked out.
     */
    public function isLockedOut(string $username, string $ip): bool
    {
        return $this->secondsUntilUnlocked($username, $ip) > 0;
    }

    /**
     * Reject the attempt before its credential is checked while the IP address or username is locked out.
     *
     * @param string $field the form field that receives the lockout message
     *
     * @throws ValidationException when the IP address or username is locked out
     */
    public function ensureNotLockedOut(string $username, string $ip, string $field): void
    {
        if (! $this->isLockedOut($username, $ip)) {
            return;
        }

        throw ValidationException::withMessages([
            $field => __('auth.throttle', ['seconds' => $this->secondsUntilUnlocked($username, $ip)]),
        ]);
    }

    /**
     * Return the seconds until neither the IP address nor the username is locked out.
     */
    public function secondsUntilUnlocked(string $username, string $ip): int
    {
        $seconds = 0;

        foreach ([$this->ipKey($ip), $this->usernameKey($username)] as $key) {
            if ($this->limiter->attempts($this->lockoutKey($key)) > 0) {
                $seconds = max($seconds, $this->limiter->availableIn($this->lockoutKey($key)));
            }
        }

        return $seconds;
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
     * Build the lockout key for a counter key, under its own prefix so no username can produce a counter
     * key that equals another username's lockout key.
     */
    private function lockoutKey(string $key): string
    {
        return 'login-lockout:'.$key;
    }

    /**
     * Return the configured lockout period in seconds.
     */
    private function lockoutSeconds(): int
    {
        return (int) config('ithildin.login_lockout_seconds');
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
