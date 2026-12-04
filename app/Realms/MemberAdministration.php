<?php

namespace App\Realms;

use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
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
     *
     * @throws AuthorizationException when the actor may not change this member's membership
     */
    public function changeRole(User $actor, User $member, Realm $realm, RealmRole $role): RealmMembership
    {
        $this->authorise($actor, $member, $realm);

        return DB::transaction(function () use ($actor, $member, $realm, $role): RealmMembership {
            $oldRole = $this->access->role($member, $realm);
            $membership = $this->memberships->changeRole($member, $realm, $role);
            $this->log($actor, $member, $realm, MembershipAction::RoleChanged, $oldRole, $role);

            return $membership;
        });
    }

    /**
     * Remove a member from the realm and log it; their notes in the realm stay.
     *
     * @throws AuthorizationException when the actor may not change this member's membership
     */
    public function remove(User $actor, User $member, Realm $realm): void
    {
        $this->authorise($actor, $member, $realm);

        DB::transaction(function () use ($actor, $member, $realm): void {
            $oldRole = $this->access->role($member, $realm);
            $this->memberships->remove($member, $realm);
            $this->log($actor, $member, $realm, MembershipAction::Removed, $oldRole, null);
        });
    }

    /**
     * Add a person who does not sign in: a user with only a name and a reader_own membership with the given relation.
     *
     * @throws AuthorizationException when the actor may not manage the members of the realm
     */
    public function addSubject(User $actor, Realm $realm, string $name, ?string $relation): User
    {
        $this->authoriseManaging($actor, $realm);

        return DB::transaction(function () use ($actor, $realm, $name, $relation): User {
            $subject = User::create(['name' => $name]);
            $this->memberships->add($subject, $realm, RealmRole::ReaderOwn, $relation);
            $this->log($actor, $subject, $realm, MembershipAction::SubjectAdded, null, RealmRole::ReaderOwn);

            return $subject;
        });
    }

    /**
     * Allow realm admins and global admins to manage members, but never let a realm admin touch
     * their own membership or that of a global admin.
     *
     * @throws AuthorizationException when the actor may not change this member's membership
     */
    private function authorise(User $actor, User $member, Realm $realm): void
    {
        $this->authoriseManaging($actor, $realm);

        if ($actor->is_global_admin) {
            return;
        }

        if ($actor->is($member)) {
            throw new AuthorizationException('You may not change your own membership.');
        }

        if ($member->is_global_admin) {
            throw new AuthorizationException('You may not change the membership of a global admin.');
        }
    }

    /**
     * Allow only the realm's admins and global admins to manage its members.
     *
     * @throws AuthorizationException when the actor may not manage the members of the realm
     */
    private function authoriseManaging(User $actor, Realm $realm): void
    {
        if (! $this->access->mayManageMembers($actor, $realm)) {
            throw new AuthorizationException('You may not manage the members of this realm.');
        }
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
