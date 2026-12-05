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
    case PersonLinked = 'person_linked';
    case PersonUnlinked = 'person_unlinked';

    /**
     * The action in words for screens.
     */
    public function label(): string
    {
        return match ($this) {
            self::SubjectAdded => __('Person added'),
            self::Invited => __('Invited'),
            self::InvitationRevoked => __('Invitation revoked'),
            self::Joined => __('Joined'),
            self::RoleChanged => __('Role changed'),
            self::Removed => __('Removed'),
            self::PersonLinked => __('Person linked'),
            self::PersonUnlinked => __('Person unlinked'),
        };
    }
}
