<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\LoginThrottle;
use App\Security\PasswordVerifier;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use App\Security\SignInCompletion;
use App\Security\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Shows the sign-in form and handles the password step.
 */
class LoginController extends Controller
{
    /**
     * @param PasswordVerifier $verifier checks the submitted credentials
     * @param LoginThrottle $throttle counts failed attempts per IP address and username
     * @param SecondFactors $factors tells whether the user must pass a second step
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     * @param SignInCompletion $signInCompletion logs in a user who needs no second step
     * @param TrustedDevices $trustedDevices tells whether the device lets the user skip the second step
     */
    public function __construct(
        private readonly PasswordVerifier $verifier,
        private readonly LoginThrottle $throttle,
        private readonly SecondFactors $factors,
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly SignInCompletion $signInCompletion,
        private readonly TrustedDevices $trustedDevices,
    ) {
    }

    /**
     * Show the sign-in form.
     */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle the password step.
     *
     * @throws ValidationException when the IP address or username is locked out, or when the
     *                             credentials do not match, with one message for every cause
     */
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $this->throttle->ensureNotLockedOut($credentials['username'], (string) $request->ip(), 'username');

        $user = $this->verifier->verify(trim($credentials['username']), $credentials['password']);

        if ($user === null) {
            $this->throttle->recordFailure($credentials['username'], (string) $request->ip());

            throw ValidationException::withMessages(['username' => __('auth.failed')]);
        }

        $request->session()->regenerate();

        $hasConfirmedFactor = $this->factors->hasConfirmed($user);

        if ($hasConfirmedFactor && ! $this->trustedDevices->isTrusted($user, $request)) {
            $this->pendingSecondStep->start($user);

            return redirect()->route('login.verify');
        }

        if (! $hasConfirmedFactor && $this->factors->isRequired($user)) {
            $this->pendingSecondStep->start($user, setupRequired: true);

            return redirect()->route('login.setup');
        }

        $this->signInCompletion->complete($user);

        if (! $hasConfirmedFactor) {
            return redirect()
                ->route('account.security.show')
                ->with('factorPromptSkipUrl', $request->session()->pull('url.intended', url('/')));
        }

        return redirect()->intended('/');
    }
}
