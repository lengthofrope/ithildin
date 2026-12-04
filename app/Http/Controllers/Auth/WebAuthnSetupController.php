<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use App\Security\SignInCompletion;
use App\Security\WebAuthnFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Registers a security key for a global admin in forced factor setup; a registered key proves the new factor,
 * so it completes the sign-in. The browser exchanges standard WebAuthn JSON with these endpoints.
 */
class WebAuthnSetupController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param SecondFactors $factors tells whether the user has confirmed a second factor
     * @param WebAuthnFactor $webAuthn runs the registration ceremony
     * @param SignInCompletion $signInCompletion logs the admin in once the new factor is registered
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly SecondFactors $factors,
        private readonly WebAuthnFactor $webAuthn,
        private readonly SignInCompletion $signInCompletion,
    ) {
    }

    /**
     * Start a registration for the admin in forced setup and return the creation options, or 401 when no
     * forced setup is pending.
     */
    public function options(): JsonResponse
    {
        $user = $this->userInSetup();

        if ($user === null) {
            return $this->unauthorized();
        }

        return response()->json($this->webAuthn->registrationOptions($user));
    }

    /**
     * Store the credential the browser created and sign the admin in, in a fresh session without the pending
     * step; 401 when no forced setup is pending.
     *
     * @throws ValidationException when the response does not answer this user's challenge or fails a check
     */
    public function store(Request $request): JsonResponse
    {
        $user = $this->userInSetup();

        if ($user === null) {
            return $this->unauthorized();
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'credential' => ['required', 'array'],
        ]);

        if ($this->webAuthn->register($user, $validated['name'], $validated['credential']) === null) {
            throw ValidationException::withMessages(['credential' => __('The security key could not be registered.')]);
        }

        $this->signInCompletion->complete($user);

        return response()->json(['redirect' => redirect()->intended('/')->getTargetUrl()]);
    }

    /**
     * Answer 401 with the sign-in URL for a request outside forced setup.
     */
    private function unauthorized(): JsonResponse
    {
        return response()->json(['redirect' => route('login')], 401);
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
