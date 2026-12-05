<?php

namespace App\Realms;

use App\Graph\ManualEntry;
use App\Graph\Neo4jConnection;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Permissions\PermissionFilter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Member changes made by an actor: authorised through RealmAccess and logged as membership events.
 */
class MemberAdministration
{
    /**
     * @param RealmAccess $access the rule for who may manage the members of a realm
     * @param MembershipManager $memberships the single writer of memberships
     * @param MembershipLog $log the single writer of membership events
     * @param ManualEntry $entry creates the person node of a member
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the one permission rule for graph reads
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly MembershipManager $memberships,
        private readonly MembershipLog $log,
        private readonly ManualEntry $entry,
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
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
     * Link the member to a visible person node of the realm, relink them, or remove the link with a null node;
     * an unchanged link is not logged and no facts move.
     *
     * @throws AuthorizationException when the actor may not change this member's membership
     * @throws ValidationException when the node is not a visible person of the realm or is linked to another member
     */
    public function linkPerson(User $actor, RealmMembership $membership, ?string $nodeId): void
    {
        $realm = $membership->realm;
        $this->authorise($actor, $membership->user, $realm);

        if ($nodeId !== null) {
            $this->assertLinkable($actor, $realm, $membership, $nodeId);
        }

        $this->applyLink($actor, $membership, $nodeId);
    }

    /**
     * Create a person named after the member through the manual entry path and link it.
     *
     * @throws AuthorizationException when the actor may not change this member's membership
     * @throws ValidationException when the member already has a linked person
     */
    public function createAndLinkPerson(User $actor, RealmMembership $membership): void
    {
        $realm = $membership->realm;
        $this->authorise($actor, $membership->user, $realm);

        DB::transaction(function () use ($actor, $membership, $realm): void {
            $fact = $this->entry->addPerson($actor, $realm, $membership->user->name);
            $this->applyLink($actor, $membership, $fact->payload['nodes'][0]['id']);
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

    /**
     * Store the link and log it unless nothing changed.
     */
    private function applyLink(User $actor, RealmMembership $membership, ?string $nodeId): void
    {
        DB::transaction(function () use ($actor, $membership, $nodeId): void {
            $membership = RealmMembership::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            $old = $membership->person_node_id;

            if ($old === $nodeId) {
                return;
            }

            $membership->update(['person_node_id' => $nodeId]);
            $this->log->record(
                $membership->realm,
                $actor,
                $nodeId === null ? MembershipAction::PersonUnlinked : MembershipAction::PersonLinked,
                $membership->user,
                null,
                null,
                oldPersonNodeId: $old,
                newPersonNodeId: $nodeId,
            );
        });
    }

    /**
     * Require a Person node the actor sees in the realm that no other member is linked to.
     *
     * @throws ValidationException
     */
    private function assertLinkable(User $actor, Realm $realm, RealmMembership $membership, string $nodeId): void
    {
        $visible = $this->permissions->visibleNode($actor, $realm, 'p');
        $found = $this->connection->client()->run(
            "MATCH (p:Person {id: \$id}) WHERE {$visible->where} RETURN p.id AS id",
            [...$visible->parameters, 'id' => $nodeId],
        );

        if ($found->isEmpty()) {
            throw ValidationException::withMessages(['person' => __('Choose a person of this realm.')]);
        }

        $taken = RealmMembership::where('realm_id', $realm->id)
            ->where('person_node_id', $nodeId)
            ->where('id', '!=', $membership->id)
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['person' => __('This person is already linked to another member.')]);
        }
    }
}
