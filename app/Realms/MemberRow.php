<?php

namespace App\Realms;

use Illuminate\Support\Carbon;

/**
 * One line of the members list: a member of a realm as an admin sees them.
 */
final readonly class MemberRow
{
    /**
     * @param int $id the member's user id
     * @param string $name the member's name
     * @param string|null $relation how the member relates to the realm's owner
     * @param RealmRole $role the member's role in the realm
     * @param string $signIn the sign-in method in words
     * @param bool $canBeInvited whether the member has no credentials yet and so can be invited to sign in
     * @param bool $changeable whether the viewer may change this member's role, remove them or invite them to sign in
     * @param int $sharedNotes shared notes the member authored that the viewer may see
     * @param int $privateNotes private notes the member authored that the viewer may see
     * @param Carbon|null $lastActiveAt the last time the member was active, or null when never
     * @param string|null $personNodeId the person node linked to the member, or null
     * @param string|null $personName the name of the linked person node as the viewer sees it, or null
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $relation,
        public RealmRole $role,
        public string $signIn,
        public bool $canBeInvited,
        public bool $changeable,
        public int $sharedNotes,
        public int $privateNotes,
        public ?Carbon $lastActiveAt,
        public ?string $personNodeId = null,
        public ?string $personName = null,
    ) {
    }
}
