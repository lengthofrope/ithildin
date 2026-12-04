<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\LoginThrottle;
use App\Security\PendingSecondStep;
use App\Security\SignInCompletion;
use App\Security\TotpFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Handles a TOTP code as the second step of the sign-in.
 */
class TotpVerificationController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param TotpFactor $totp verifies the code against the confirmed secret
     * @param SignInCompletion $signInCompletion logs the user in once the code is accepted
     * @param LoginThrottle $throttle counts failed codes together with failed password steps
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly TotpFactor $totp,
        private readonly SignInCompletion $signInCompletion,
        private readonly LoginThrottle $throttle,
    ) {
    }

    /**
     * Sign the user of the pending second step in with a valid code, or send a visitor without an unexpired
     * pending step back to sign-in.
     *
     * @throws ValidationException when the username or IP address is locked out, or when the code is invalid,
     *                             reused or from an older time step than the last accepted
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $validated = $request->validate(['code' => ['required', 'string']]);

        $this->ensureNotLockedOut($user->username, (string) $request->ip());

        if (! $this->totp->verify($user, $validated['code'])) {
            $this->throttle->recordFailure($user->username, (string) $request->ip());

            throw ValidationException::withMessages(['code' => __('The code is not valid.')]);
        }

        $this->signInCompletion->complete($user);

        return redirect()->intended('/');
    }

    /**
     * Reject the code before it is checked while the username or IP address is locked out, so a valid code
     * is neither accepted nor counted during the lockout.
     *
     * @throws ValidationException when the username or IP address is locked out
     */
    private function ensureNotLockedOut(string $username, string $ip): void
    {
        if (! $this->throttle->isLockedOut($username, $ip)) {
            return;
        }

        throw ValidationException::withMessages([
            'code' => __('auth.throttle', ['seconds' => $this->throttle->secondsUntilUnlocked($username, $ip)]),
        ]);
    }
}
