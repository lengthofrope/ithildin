<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Security\RecoveryCodes;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Lets a signed-in user see how many recovery codes are left and (re)generate them under Account › Security.
 */
class RecoveryCodeController extends Controller
{
    /**
     * @param RecoveryCodes $recoveryCodes generates and counts the user's recovery codes
     */
    public function __construct(private readonly RecoveryCodes $recoveryCodes)
    {
    }

    /**
     * Show how many unused recovery codes the user has left.
     */
    public function show(Request $request): View
    {
        return view('account.recovery-codes', ['remaining' => $this->recoveryCodes->remaining($request->user())]);
    }

    /**
     * Replace the user's recovery codes with new ones and show them in this response only; they are neither
     * stored in plain text nor cached by the browser.
     */
    public function store(Request $request): Response
    {
        $codes = $this->recoveryCodes->generate($request->user());

        return response()
            ->view('account.recovery-codes', ['codes' => $codes, 'remaining' => count($codes)])
            ->header('Cache-Control', 'no-store');
    }
}
