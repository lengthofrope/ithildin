<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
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
     */
    public function __construct(private readonly PasswordVerifier $verifier)
    {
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
     * @throws ValidationException when the credentials do not match, with one message for every cause
     */
    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $user = $this->verifier->verify(trim($credentials['username']), $credentials['password']);

        if ($user === null) {
            throw ValidationException::withMessages(['username' => __('auth.failed')]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/');
    }
}
