<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Checks a username and password pair for the password step of the sign-in.
 */
class PasswordVerifier
{
    private const string DUMMY_HASH_CACHE_KEY = 'security:dummy-password-hash';

    /**
     * Return the user the credentials belong to, or null when they do not match.
     *
     * An unknown username, or a user without a password, is checked against a
     * dummy hash, so its response time cannot tell it apart from a wrong password.
     */
    public function verify(string $username, string $password): ?User
    {
        $user = User::query()
            ->where('username', $username)
            ->whereNotNull('password')
            ->first();

        if ($user === null) {
            Hash::check($password, $this->dummyHash());

            return null;
        }

        return Hash::check($password, $user->password) ? $user : null;
    }

    /**
     * Return a hash of a random secret made with the current hashing settings.
     */
    private function dummyHash(): string
    {
        $hash = Cache::get(self::DUMMY_HASH_CACHE_KEY);

        if (! is_string($hash) || Hash::needsRehash($hash)) {
            $hash = Hash::make(Str::random(40));
            Cache::forever(self::DUMMY_HASH_CACHE_KEY, $hash);
        }

        return $hash;
    }
}
