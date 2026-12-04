<?php

namespace App\Http\Controllers;

use App\Invitations\Invitations;
use Illuminate\View\View;

/**
 * Shows the page behind an invitation link.
 */
class InvitationController extends Controller
{
    /**
     * @param Invitations $invitations finds the invitation behind a token
     */
    public function __construct(private readonly Invitations $invitations)
    {
    }

    /**
     * Show the form to accept the invitation with a new username and password.
     */
    public function show(string $token): View
    {
        return view('invitations.show', [
            'invitation' => $this->invitations->findUsable($token),
            'token' => $token,
        ]);
    }
}
