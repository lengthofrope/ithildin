<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use App\Security\SignInCompletion;
use App\Security\TotpFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Sets up and confirms TOTP for a global admin in forced factor setup; a confirmed code proves the new
 * factor, so it completes the sign-in.
 */
class TotpSetupController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param SecondFactors $factors tells whether the user has confirmed a second factor
     * @param TotpFactor $totp sets up and confirms the TOTP secret
     * @param SignInCompletion $signInCompletion logs the admin in once the new factor is confirmed
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly SecondFactors $factors,
        private readonly TotpFactor $totp,
        private readonly SignInCompletion $signInCompletion,
    ) {
    }

    /**
     * Give the admin in forced setup a new TOTP secret and return to the setup screen.
     */
    public function store(): RedirectResponse
    {
        $user = $this->userInSetup();

        if ($user === null) {
            return redirect()->route('login');
        }

        $this->totp->setUp($user);

        return redirect()->route('login.setup');
    }

    /**
     * Confirm the secret with a code and sign the admin in, in a fresh session without the pending step.
     *
     * @throws ValidationException when the code is not valid for the secret
     */
    public function confirm(Request $request): RedirectResponse
    {
        $user = $this->userInSetup();

        if ($user === null) {
            return redirect()->route('login');
        }

        $validated = $request->validate(['code' => ['required', 'string']]);

        if (! $this->totp->confirm($user, $validated['code'])) {
            throw ValidationException::withMessages(['code' => __('The code is not valid.')]);
        }

        $this->signInCompletion->complete($user);

        return redirect()->intended('/');
    }

    /**
     * Return the user of an unexpired pending step that requires factor setup and has no confirmed factor yet,
     * or null otherwise.
     */
    private function userInSetup(): ?User
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null || ! $this->pendingSecondStep->setupRequired() || $this->factors->hasConfirmed($user)) {
            return null;
        }

        return $user;
    }
}
