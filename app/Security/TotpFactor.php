<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

/**
 * Sets up and confirms a user's TOTP second factor; a secret only counts as a factor once
 * a code made from it has been confirmed.
 */
class TotpFactor
{
    /**
     * @param Google2FA $google2fa generates secrets and checks codes
     * @param SecondFactors $secondFactors keeps a global admin from resetting their last factor
     */
    public function __construct(private readonly Google2FA $google2fa, private readonly SecondFactors $secondFactors)
    {
    }

    /**
     * Give the user a new secret, stored encrypted, and drop any earlier confirmation and last used
     * time step, so the secret counts as a factor only after a code made from it is confirmed; also
     * resets TOTP, whose old codes cannot match the new secret. A global admin cannot reset TOTP that is
     * their only confirmed factor.
     *
     * @return string the new base32 secret, to show to the user once for their authenticator app
     *
     * @throws ValidationException on `totp` when TOTP is the only confirmed factor of a global admin
     */
    public function setUp(User $user): string
    {
        return $this->secondFactors->keepingOneForGlobalAdmin($user, 'totp', function () use ($user) {
            $secret = $this->google2fa->generateSecretKey();

            $user->forceFill([
                'totp_secret' => $secret,
                'totp_confirmed_at' => null,
                'totp_last_used_step' => null,
            ])->save();

            return $secret;
        });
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

        return $step !== null && $this->claimStep($user, $step, ['totp_confirmed_at' => now()]);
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

        return $step !== null && $this->claimStep($user, $step);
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

    /**
     * Store the time step as the user's last used one, together with the given attributes, only while the
     * stored last used time step is still older, so two requests with the same code cannot both succeed.
     *
     * @param array<string, mixed> $attributes further columns to store with the time step
     * @return bool whether this call stored the time step
     */
    private function claimStep(User $user, int $step, array $attributes = []): bool
    {
        $claimed = User::query()
            ->whereKey($user->getKey())
            ->where(fn (Builder $query) => $query
                ->whereNull('totp_last_used_step')
                ->orWhere('totp_last_used_step', '<', $step))
            ->update(['totp_last_used_step' => $step, ...$attributes]) === 1;

        $user->refresh();

        return $claimed;
    }
}
