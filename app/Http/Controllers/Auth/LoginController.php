<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\LoginThrottle;
use App\Security\PasswordVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
     */
    public function __construct(
        private readonly PasswordVerifier $verifier,
        private readonly LoginThrottle $throttle,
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

        $this->ensureNotLockedOut($credentials['username'], (string) $request->ip());

        $user = $this->verifier->verify(trim($credentials['username']), $credentials['password']);

        if ($user === null) {
            $this->throttle->recordFailure($credentials['username'], (string) $request->ip());

            throw ValidationException::withMessages(['username' => __('auth.failed')]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/');
    }

    /**
     * Reject the attempt before the password is checked while the IP address or username is locked out.
     *
     * @throws ValidationException when the IP address or username is locked out
     */
    private function ensureNotLockedOut(string $username, string $ip): void
    {
        if (! $this->throttle->isLockedOut($username, $ip)) {
            return;
        }

        throw ValidationException::withMessages([
            'username' => __('auth.throttle', ['seconds' => $this->throttle->secondsUntilUnlocked($username, $ip)]),
        ]);
    }
}
