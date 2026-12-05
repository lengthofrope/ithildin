<?php

namespace App\Discovery;

use App\Graph\Neo4jConnection;
use App\Models\DiscoverySuggestion;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\RealmAccess;
use Illuminate\Support\Collection;

/**
 * The stored discovery results a user may see now: a suggestion shows only when every edge it is based on passes the
 * permission filter for the viewer at this moment, so a private note, a hidden fact or a withdrawal hides it without
 * recomputing.
 */
class VisibleDiscovery
{
    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $filter the single rule for which edges a user may see
     * @param RealmAccess $access the rule for who may be in which realm
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $filter,
        private readonly RealmAccess $access,
    ) {
    }

    /**
     * The realm's suggestions whose basis edges the user may all see, highest score first; none without realm access.
     *
     * @return Collection<int, DiscoverySuggestion>
     */
    public function suggestions(User $user, Realm $realm): Collection
    {
        if (! $this->access->allows($user, $realm)) {
            return new Collection();
        }

        $suggestions = DiscoverySuggestion::query()->where('realm_id', $realm->id)
            ->orderBy('for_person_id')->orderByDesc('score')->orderBy('item_node_id')->get();
        $visible = $this->visibleEdgeIds($user, $realm, $suggestions->flatMap->basis_edge_ids->unique()->values()->all());

        return $suggestions->filter(
            fn (DiscoverySuggestion $suggestion) => collect($suggestion->basis_edge_ids)->every(fn (string $id) => isset($visible[$id])),
        )->values();
    }

    /**
     * The ids among the given edge ids that pass the permission filter for the user now, as a set.
     *
     * @param list<string> $edgeIds
     * @return array<string, true>
     */
    private function visibleEdgeIds(User $user, Realm $realm, array $edgeIds): array
    {
        if ($edgeIds === []) {
            return [];
        }

        $condition = $this->filter->cypher($user, $realm, 'r');
        $types = CommonNeighbourSuggestions::TASTE_TYPES;
        $rows = $this->connection->client()->run(
            "MATCH ()-[r:{$types}]->() WHERE r.id IN \$basisEdgeIds AND {$condition->where} RETURN DISTINCT r.id AS id",
            [...$condition->parameters, 'basisEdgeIds' => $edgeIds],
        );

        return collect($rows)->mapWithKeys(fn ($row) => [$row->get('id') => true])->all();
    }
}
