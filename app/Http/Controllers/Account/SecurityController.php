<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Security\RecoveryCodes;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows Account › Security: the user's security keys, TOTP state, recovery codes and trusted devices in one place.
 */
class SecurityController extends Controller
{
    /**
     * @param RecoveryCodes $recoveryCodes counts the user's unused recovery codes
     */
    public function __construct(private readonly RecoveryCodes $recoveryCodes)
    {
    }

    /**
     * Show the security overview of the signed-in user.
     */
    public function show(Request $request): View
    {
        $user = $request->user();

        return view('account.security', [
            'securityKeys' => $user->webAuthnCredentials()->get(['id', 'name', 'created_at', 'last_used_at']),
            'totpConfirmed' => $user->totp_confirmed_at !== null,
            'factorPromptSkipUrl' => $request->session()->get('factorPromptSkipUrl'),
            'remainingRecoveryCodes' => $this->recoveryCodes->remaining($user),
        ]);
    }
}
