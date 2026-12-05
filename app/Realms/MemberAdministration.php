<?php

namespace App\Realms;

use App\Models\Realm;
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
     * @param MembershipLog $log the single writer of membership events
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly MembershipManager $memberships,
        private readonly MembershipLog $log,
    ) {
    }

    /**
     * Give a member another role in the realm and log the change; an unchanged role is not logged.
     *
     * @throws AuthorizationException when the actor may not change this member's membership
     */
    public function changeRole(User $actor, User $member, Realm $realm, RealmRole $role): void
    {
        $this->authorise($actor, $member, $realm);

        DB::transaction(function () use ($actor, $member, $realm, $role): void {
            $oldRole = $this->memberships->changeRole($member, $realm, $role);

            if ($oldRole === $role) {
                return;
            }

            $this->log->record($realm, $actor, MembershipAction::RoleChanged, $member, $oldRole, $role);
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
            $oldRole = $this->memberships->remove($member, $realm);
            $this->log->record($realm, $actor, MembershipAction::Removed, $member, $oldRole, null);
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
            $this->log->record($realm, $actor, MembershipAction::SubjectAdded, $subject, null, RealmRole::ReaderOwn);

            return $subject;
        });
    }

    /**
     * Whether the actor may change this member's membership: realm admins and global admins may,
     * but a realm admin never their own membership or that of a global admin.
     */
    public function mayChange(User $actor, User $member, Realm $realm): bool
    {
        if (! $this->access->mayManageMembers($actor, $realm)) {
            return false;
        }

        return $actor->is_global_admin || (! $actor->is($member) && ! $member->is_global_admin);
    }

    /**
     * Refuse a change the actor may not make.
     *
     * @throws AuthorizationException when the actor may not change this member's membership
     */
    private function authorise(User $actor, User $member, Realm $realm): void
    {
        $this->authoriseManaging($actor, $realm);

        if (! $this->mayChange($actor, $member, $realm)) {
            throw new AuthorizationException(
                $actor->is($member)
                    ? 'You may not change your own membership.'
                    : 'You may not change the membership of a global admin.'
            );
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
}
