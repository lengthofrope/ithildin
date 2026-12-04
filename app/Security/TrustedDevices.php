<?php

namespace App\Security;

use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Lets a user skip the second step on a device they trusted: the device keeps a random token in a cookie,
 * of which only a hash is stored, for LIFETIME_DAYS days.
 */
class TrustedDevices
{
    public const string COOKIE = 'trusted_device';

    public const int LIFETIME_DAYS = 30;

    /**
     * Trust the current device for the user: store the hash of a new token and queue the cookie that holds it.
     */
    public function trust(User $user): void
    {
        $token = Str::random(64);
        $expiresAt = now()->addDays(self::LIFETIME_DAYS);

        TrustedDevice::query()->create([
            'user_id' => $user->getKey(),
            'token_hash' => $this->hash($token),
            'expires_at' => $expiresAt,
        ]);

        Cookie::queue(Cookie::make(self::COOKIE, $token, (int) now()->diffInMinutes($expiresAt)));
    }

    /**
     * Tell whether the request comes from a device the user trusted: its cookie holds a token of this user
     * that has not expired.
     */
    public function isTrusted(User $user, Request $request): bool
    {
        $token = $request->cookie(self::COOKIE);

        if (! is_string($token) || $token === '') {
            return false;
        }

        return TrustedDevice::query()
            ->where('user_id', $user->getKey())
            ->where('token_hash', $this->hash($token))
            ->where('expires_at', '>', now())
            ->exists();
    }

    /**
     * Revoke every device the user trusted by deleting all of their tokens, so each device needs the second step
     * again.
     */
    public function revokeAll(User $user): void
    {
        TrustedDevice::query()->where('user_id', $user->getKey())->delete();
    }

    /**
     * Hash a token the way it is stored.
     */
    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
