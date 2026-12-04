<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\LoginThrottle;
use App\Security\PendingSecondStep;
use App\Security\SignInCompletion;
use App\Security\WebAuthnFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Handles a security key or passkey assertion as the second step of the sign-in; the browser exchanges
 * standard WebAuthn JSON with these endpoints.
 */
class WebAuthnVerificationController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param WebAuthnFactor $webAuthn runs the assertion ceremony against the user's own credentials
     * @param SignInCompletion $signInCompletion logs the user in once the assertion is accepted
     * @param LoginThrottle $throttle counts rejected assertions together with failed password steps
     */
    public function __construct(
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly WebAuthnFactor $webAuthn,
        private readonly SignInCompletion $signInCompletion,
        private readonly LoginThrottle $throttle,
    ) {
    }

    /**
     * Return the request options for `navigator.credentials.get()`, bound to the user of the pending second
     * step, or 401 without an unexpired pending step.
     */
    public function options(): JsonResponse
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return response()->json(['redirect' => route('login')], 401);
        }

        return response()->json($this->webAuthn->assertionOptions($user));
    }

    /**
     * Sign the user of the pending second step in with an assertion of one of their registered credentials and
     * return where the browser goes next, trusting the device when asked, or 401 without an unexpired pending step.
     *
     * @throws ValidationException when the username or IP address is locked out, or when the assertion is rejected
     */
    public function store(Request $request): JsonResponse
    {
        $user = $this->pendingSecondStep->user();

        if ($user === null) {
            return response()->json(['redirect' => route('login')], 401);
        }

        $validated = $request->validate(['credential' => ['required', 'array'], 'trust_device' => ['boolean']]);

        $this->throttle->ensureNotLockedOut($user->username, (string) $request->ip(), 'credential');

        if (! $this->webAuthn->verify($user, $validated['credential'])) {
            $this->throttle->recordFailure($user->username, (string) $request->ip());

            throw ValidationException::withMessages(['credential' => __('The security key was not accepted.')]);
        }

        $this->signInCompletion->complete($user, $request->boolean('trust_device'));

        return response()->json(['redirect' => redirect()->intended('/')->getTargetUrl()]);
    }
}
