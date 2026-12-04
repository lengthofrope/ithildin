<?php

namespace App\Realms;

use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Member changes made by an actor: authorised through RealmAccess and logged as membership events.
 */
class MemberAdministration
{
    /**
     * @param RealmAccess $access the rule for who may manage the members of a realm
     * @param MembershipManager $memberships the single writer of memberships
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly MembershipManager $memberships,
    ) {
    }

    /**
     * Give a member another role in the realm and log the change.
     */
    public function changeRole(User $actor, User $member, Realm $realm, RealmRole $role): RealmMembership
    {
        return DB::transaction(function () use ($actor, $member, $realm, $role): RealmMembership {
            $oldRole = $this->access->role($member, $realm);
            $membership = $this->memberships->changeRole($member, $realm, $role);
            $this->log($actor, $member, $realm, MembershipAction::RoleChanged, $oldRole, $role);

            return $membership;
        });
    }

    /**
     * Record a membership change.
     */
    private function log(User $actor, User $member, Realm $realm, MembershipAction $action, ?RealmRole $oldRole, ?RealmRole $newRole): void
    {
        MembershipEvent::create([
            'realm_id' => $realm->id,
            'actor_id' => $actor->id,
            'subject_id' => $member->id,
            'action' => $action,
            'old_role' => $oldRole,
            'new_role' => $newRole,
        ]);
    }
}
