<?php

namespace App\Invitations;

use RuntimeException;

/**
 * The invitation token cannot be used: it is unknown, expired, revoked or already accepted. One error for every case, so a visitor learns nothing about which.
 */
class InvitationUnavailable extends RuntimeException
{
    /**
     * Create the error with the one message shown for every unusable token.
     */
    public function __construct()
    {
        parent::__construct('This invitation is no longer valid.');
    }
}
