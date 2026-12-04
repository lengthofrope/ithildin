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
     * Give the user a new secret, stored encrypted, and drop any earlier confirmation and last used
     * time step, so the secret counts as a factor only after a code made from it is confirmed; also
     * resets TOTP, whose old codes cannot match the new secret.
     *
     * @return string the new base32 secret, to show to the user once for their authenticator app
     */
    public function setUp(User $user): string
    {
        $secret = $this->google2fa->generateSecretKey();

        $user->forceFill([
            'totp_secret' => $secret,
            'totp_confirmed_at' => null,
            'totp_last_used_step' => null,
        ])->save();

        return $secret;
    }

    /**
     * Confirm the user's secret with a code from their authenticator app, which makes it a factor;
     * the code's time step is remembered so the same code cannot be used again.
     *
     * @return bool whether the code was valid and the secret is now confirmed
     */
    public function confirm(User $user, string $code): bool
    {
        $step = $this->acceptableStep($user, $code);

        if ($step === null) {
            return false;
        }

        $user->forceFill([
            'totp_confirmed_at' => now(),
            'totp_last_used_step' => $step,
        ])->save();

        return true;
    }

    /**
     * Verify a code from the user's authenticator app as the second step; only a confirmed secret counts,
     * and the code's time step is remembered so neither it nor a code from an earlier time step works again.
     *
     * @return bool whether the code was valid for the confirmed secret
     */
    public function verify(User $user, string $code): bool
    {
        if ($user->totp_confirmed_at === null) {
            return false;
        }

        $step = $this->acceptableStep($user, $code);

        if ($step === null) {
            return false;
        }

        $user->forceFill(['totp_last_used_step' => $step])->save();

        return true;
    }

    /**
     * Return the secret that is set up but not yet confirmed, or null when there is none.
     */
    public function unconfirmedSecret(User $user): ?string
    {
        return $user->totp_confirmed_at === null ? $user->totp_secret : null;
    }

    /**
     * Build the otpauth link an authenticator app reads, usually from a QR code, to add the secret.
     */
    public function provisioningUri(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->username, $secret);
    }

    /**
     * Return the time step of a code that is valid for the user's secret and newer than the last used
     * time step, or null when the code is malformed, wrong, reused or older; whitespace in the code is ignored.
     */
    private function acceptableStep(User $user, string $code): ?int
    {
        $code = preg_replace('/\s+/', '', $code);

        if ($user->totp_secret === null || preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        $step = $this->google2fa->verifyKeyNewer($user->totp_secret, $code, $user->totp_last_used_step ?? 0);

        return $step === false ? null : $step;
    }
}
