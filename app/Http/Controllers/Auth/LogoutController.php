<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Security\PendingSecondStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Ends a sign-in: an authenticated session as well as a pending second step or forced factor setup.
 */
class LogoutController extends Controller
{
    /**
     * @param PendingSecondStep $pendingSecondStep holds the user between the password step and the second step
     */
    public function __construct(private readonly PendingSecondStep $pendingSecondStep)
    {
    }

    /**
     * Log the user out, drop the pending second step, invalidate the session and regenerate the CSRF token.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $this->pendingSecondStep->clear();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
