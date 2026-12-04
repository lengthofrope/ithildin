<?php

namespace App\Invitations;

use RuntimeException;

/**
 * A usable invitation that the signed-in account cannot accept; nothing changes and the invitation stays usable for someone who can.
 */
class InvitationRefused extends RuntimeException
{
    /**
     * The account is already a member of the invitation's realm.
     */
    public static function alreadyMember(): self
    {
        return new self('You are already a member of this realm.');
    }

    /**
     * The invitation gives a subject-only member credentials, so only that person can accept it.
     */
    public static function forSubject(): self
    {
        return new self('This invitation is for someone else.');
    }
}
