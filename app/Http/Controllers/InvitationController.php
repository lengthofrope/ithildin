<?php

namespace App\Http\Controllers;

use App\Invitations\InvitationUnavailable;
use App\Invitations\Invitations;
use App\Security\PendingSecondStep;
use App\Security\SecondFactors;
use App\Security\SignInCompletion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Shows the page behind an invitation link and accepts the invitation.
 */
class InvitationController extends Controller
{
    /**
     * @param Invitations $invitations finds and accepts the invitation behind a token
     * @param SecondFactors $factors tells whether the new user must set up a second factor before signing in
     * @param PendingSecondStep $pendingSecondStep holds the new user until their forced factor setup is done
     * @param SignInCompletion $signInCompletion logs in a new user who needs no second factor
     */
    public function __construct(
        private readonly Invitations $invitations,
        private readonly SecondFactors $factors,
        private readonly PendingSecondStep $pendingSecondStep,
        private readonly SignInCompletion $signInCompletion,
    ) {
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
            return $this->unavailable($unavailable);
        }

        return response()->view('invitations.show', ['invitation' => $invitation, 'token' => $token]);
    }

    /**
     * Accept the invitation with the posted username and password and sign the new user in; a new user who must have a second factor,
     * such as an invited realm admin, stays signed out and is sent to forced factor setup first.
     */
    public function store(Request $request, string $token): RedirectResponse|Response
    {
        $credentials = $request->validate([
            'username' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed'],
        ]);

        try {
            $user = $this->invitations->accept($token, trim($credentials['username']), $credentials['password']);
        } catch (InvitationUnavailable $unavailable) {
            return $this->unavailable($unavailable);
        }

        if ($this->factors->isRequired($user)) {
            $request->session()->regenerate();
            $this->pendingSecondStep->start($user, setupRequired: true);

            return redirect()->route('login.setup');
        }

        $this->signInCompletion->complete($user);

        return redirect()->route('account.security.show')->with('factorPromptSkipUrl', url('/'));
    }

    /**
     * The one "no longer valid" page for every unusable token.
     */
    private function unavailable(InvitationUnavailable $unavailable): Response
    {
        return response()->view('invitations.unavailable', ['message' => $unavailable->getMessage()], Response::HTTP_GONE);
    }
}
