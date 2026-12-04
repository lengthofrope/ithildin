<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\LoginThrottle;
use App\Security\PendingSecondStep;
use App\Security\RecoveryCodes;
use App\Security\SignInCompletion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Handles a recovery code as the second step of the sign-in.
 */
class RecoveryCodeVerificationController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param RecoveryCodes $recoveryCodes accepts each of the user's recovery codes once
     * @param SignInCompletion $signInCompletion logs the user in once the code is accepted
     * @param LoginThrottle $throttle counts failed codes together with failed password steps
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly RecoveryCodes $recoveryCodes,
        private readonly SignInCompletion $signInCompletion,
        private readonly LoginThrottle $throttle,
    ) {
    }

    /**
     * Sign the user of the pending second step in with an unused recovery code, which is used up, trusting the
     * device when asked, or send
     * a visitor without an unexpired pending step back to sign-in.
     *
     * @throws ValidationException when the username or IP address is locked out, or when the code is unknown
     *                             or already used
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return redirect()->route('login');
        }

        $validated = $request->validate(['recovery_code' => ['required', 'string'], 'trust_device' => ['boolean']]);

        $this->throttle->ensureNotLockedOut($user->username, (string) $request->ip(), 'recovery_code');

        if (! $this->recoveryCodes->use($user, $validated['recovery_code'])) {
            $this->throttle->recordFailure($user->username, (string) $request->ip());

            throw ValidationException::withMessages(['recovery_code' => __('The recovery code is not valid.')]);
        }

        $this->signInCompletion->complete($user, $request->boolean('trust_device'));

        return redirect()->intended('/');
    }
}
