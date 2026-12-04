<?php

namespace App\Security;

use App\Models\User;
use PragmaRX\Google2FA\Google2FA;

/**
 * Sets up and confirms a user's TOTP second factor; a secret only counts as a factor once
 * a code made from it has been confirmed.
 */
class TotpFactor
{
    /**
     * @param Google2FA $google2fa generates secrets and checks codes
     */
    public function __construct(private readonly Google2FA $google2fa)
    {
    }

    /**
     * Give the user a new secret, stored encrypted, and drop any earlier confirmation, so the
     * secret counts as a factor only after a code made from it is confirmed; also resets TOTP.
     *
     * @return string the new base32 secret, to show to the user once for their authenticator app
     */
    public function setUp(User $user): string
    {
        $secret = $this->google2fa->generateSecretKey();

        $user->forceFill([
            'totp_secret' => $secret,
            'totp_confirmed_at' => null,
        ])->save();

        return $secret;
    }
}
