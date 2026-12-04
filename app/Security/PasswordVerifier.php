<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Checks a username and password pair for the password step of the sign-in.
 */
class PasswordVerifier
{
    /**
     * Return the user the credentials belong to, or null when they do not match.
     */
    public function verify(string $username, string $password): ?User
    {
        $user = User::query()->where('username', $username)->first();

        if ($user === null || ! Hash::check($password, $user->password)) {
            return null;
        }

        return $user;
    }
}
