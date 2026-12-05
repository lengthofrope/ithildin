<?php

namespace App\Graph;

use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\MembershipLog;
use App\Realms\RealmAccess;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Merges two nodes of one label in a realm on behalf of a realm admin or global admin: the removed node's edges keep their ids and provenance on the survivor, its names become aliases, later writes naming it land on the survivor and a member linked to it is linked to the survivor.
 */
class NodeMerge
{
    /**
     * @param GraphAmendments $amendments the only recorder of graph amendments
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param RealmAccess $access the rule for who holds which role in a realm
     * @param MembershipLog $log the record of membership changes
     */
    public function __construct(
        private readonly GraphAmendments $amendments,
        private readonly Neo4jConnection $connection,
        private readonly RealmAccess $access,
        private readonly MembershipLog $log,
    ) {
    }

    /**
     * Merge the removed node into the survivor; the names of the removed node are read after taking the node locks of both nodes, so an alias amendment of either that runs meanwhile is never lost.
     *
     * @throws AuthorizationException when the actor is neither a realm admin of the realm nor a global admin
     * @throws GraphWriteRefused when the nodes are the same, not both in the realm, of different labels, share an edge or are both linked to a member
     */
    public function merge(User $actor, Realm $realm, string $survivorId, string $removedId): GraphAmendment
    {
        $this->authorize($actor, $realm);

        if ($survivorId === $removedId) {
            throw new GraphWriteRefused('A node cannot be merged into itself.');
        }

        return DB::transaction(function () use ($actor, $realm, $survivorId, $removedId): GraphAmendment {
            $this->amendments->lockNodes([$survivorId, $removedId]);

            $survivor = $this->node($realm, $survivorId);
            $removed = $this->node($realm, $removedId);

            if ($survivor['label'] !== $removed['label']) {
                throw new GraphWriteRefused("A {$removed['label']} cannot be merged into a {$survivor['label']}.");
            }

            $this->moveMemberLink($actor, $realm, $survivorId, $removedId);

            return $this->amendments->merge($actor, $realm, $survivorId, $removedId, [$removed['name'], ...$removed['aliases']]);
        });
    }

    /**
     * Throw unless the actor is a realm admin of the realm or a global admin.
     *
     * @throws AuthorizationException when the actor may not merge nodes in the realm
     */
    public function authorize(User $actor, Realm $realm): void
    {
        if (! $actor->is_global_admin && $this->access->role($actor, $realm) !== RealmRole::RealmAdmin) {
            throw new AuthorizationException('Only realm admins and global admins may merge nodes.');
        }
    }

    /**
     * Link the member linked to the removed node to the survivor and log it; refuse when a member is linked to each.
     *
     * @throws GraphWriteRefused when both nodes are linked to a member
     */
    private function moveMemberLink(User $actor, Realm $realm, string $survivorId, string $removedId): void
    {
        $links = RealmMembership::query()->where('realm_id', $realm->id)->whereIn('person_node_id', [$survivorId, $removedId])->lockForUpdate()->get()->keyBy('person_node_id');

        if ($links->count() === 2) {
            throw new GraphWriteRefused('Both persons are linked to a member; unlink one of them before merging.');
        }

        $membership = $links->get($removedId);

        if ($membership === null) {
            return;
        }

        $membership->update(['person_node_id' => $survivorId]);
        $this->log->record($realm, $actor, MembershipAction::PersonLinked, $membership->user, null, null, oldPersonNodeId: $removedId, newPersonNodeId: $survivorId);
    }

    /**
     * The label, name and aliases of an ontology node of the realm.
     *
     * @return array{label: string, name: string, aliases: list<string>}
     *
     * @throws GraphWriteRefused when the realm holds no such node
     */
    private function node(Realm $realm, string $id): array
    {
        $rows = $this->connection->client()->run(
            'MATCH (n {id: $id, realm_id: $realmId}) WHERE n.name IS NOT NULL OR n.title IS NOT NULL RETURN labels(n)[0] AS label, coalesce(n.name, n.title) AS name, coalesce(n.aliases, []) AS aliases',
            ['id' => $id, 'realmId' => $realm->id],
        );

        if ($rows->isEmpty()) {
            throw new GraphWriteRefused("Node {$id} is not a node of this realm.");
        }

        $node = $rows->first();

        return ['label' => $node->get('label'), 'name' => (string) $node->get('name'), 'aliases' => $node->get('aliases')->toArray()];
    }
}
