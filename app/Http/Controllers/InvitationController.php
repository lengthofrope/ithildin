<?php

namespace App\Http\Controllers;

use App\Invitations\InvitationUnavailable;
use App\Invitations\Invitations;
use Illuminate\Http\Response;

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
     * Show the form to accept the invitation with a new username and password, or the join button to a signed-in user;
     * an unknown, expired, revoked or accepted token gets the one "no longer valid" page, which does not say which case applies.
     */
    public function show(string $token): Response
    {
        try {
            $invitation = $this->invitations->findUsable($token);
        } catch (InvitationUnavailable $unavailable) {
            return response()->view('invitations.unavailable', ['message' => $unavailable->getMessage()], Response::HTTP_GONE);
        }

        return response()->view('invitations.show', ['invitation' => $invitation, 'token' => $token]);
    }
}
