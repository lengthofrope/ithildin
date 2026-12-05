<?php

namespace App\Realms;

use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\User;

/**
 * The single writer of membership events: records who changed whose membership in which realm, how, and the role before and after.
 */
class MembershipLog
{
    /**
     * Record a membership change; the subject may be null only for an invitation to a person without a user row.
     */
    public function record(
        Realm $realm,
        ?User $actor,
        MembershipAction $action,
        ?User $subject,
        ?RealmRole $oldRole,
        ?RealmRole $newRole,
        ?Invitation $invitation = null,
        ?string $oldPersonNodeId = null,
        ?string $newPersonNodeId = null,
    ): MembershipEvent {
        return MembershipEvent::create([
            'realm_id' => $realm->id,
            'actor_id' => $actor?->id,
            'subject_id' => $subject?->id,
            'invitation_id' => $invitation?->id,
            'action' => $action,
            'old_role' => $oldRole,
            'new_role' => $newRole,
            'old_person_node_id' => $oldPersonNodeId,
            'new_person_node_id' => $newPersonNodeId,
        ]);
    }
}
