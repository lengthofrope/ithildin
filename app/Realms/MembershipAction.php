<?php

namespace App\Realms;

/**
 * The kinds of membership change recorded in the membership log.
 */
enum MembershipAction: string
{
    case SubjectAdded = 'subject_added';
    case Invited = 'invited';
    case InvitationRevoked = 'invitation_revoked';
    case Joined = 'joined';
    case RoleChanged = 'role_changed';
    case Removed = 'removed';
}
