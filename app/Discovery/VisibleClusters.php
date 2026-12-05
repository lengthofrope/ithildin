<?php

namespace App\Discovery;

use App\Graph\Neo4jConnection;
use App\Models\InterestCluster;
use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\RealmAccess;
use Illuminate\Support\Collection;

/**
 * The stored interest clusters of a realm trimmed to what a viewer may see now: one Cypher read finds the basis edges that
 * pass {@see PermissionFilter::cypher()} for the viewer, an interest stays while visible edges link it to at least two
 * members, a member stays while a visible edge links them to a remaining interest, and a cluster shows only while at least
 * two members and one interest remain.
 */
class VisibleClusters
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
     * The realm's clusters as the user may see them, in stored order; nothing without access to the realm.
     *
     * @return list<VisibleCluster>
     */
    public function clusters(User $user, Realm $realm): array
    {
        if (! $this->access->allows($user, $realm)) {
            return [];
        }

        $stored = InterestCluster::query()->where('realm_id', $realm->id)->orderBy('id')->get();

        if ($stored->isEmpty()) {
            return [];
        }

        $visible = $this->visibleEdges($user, $realm, $stored->pluck('basis_edge_ids')->flatten()->unique()->values()->all());

        return $stored->map(fn (InterestCluster $cluster) => $this->trimmed($cluster, $visible))->filter()->values()->all();
    }

    /**
     * The given interest edges that pass the permission filter for the user now, keyed by edge id with the person and item they link.
     *
     * @param list<string> $edgeIds
     * @return array<string, array{person: string, item: string}>
     */
    private function visibleEdges(User $user, Realm $realm, array $edgeIds): array
    {
        $condition = $this->filter->cypher($user, $realm, 'r');
        $types = CommonNeighbourSuggestions::TASTE_TYPES.'|DOES';
        $rows = $this->connection->client()->run(
            "MATCH (p)-[r:{$types}]->(i) WHERE r.id IN \$edgeIds AND {$condition->where} RETURN r.id AS edge, p.id AS person, i.id AS item",
            [...$condition->parameters, 'edgeIds' => $edgeIds],
        );
        $visible = [];

        foreach ($rows as $row) {
            $visible[(string) $row->get('edge')] = ['person' => (string) $row->get('person'), 'item' => (string) $row->get('item')];
        }

        return $visible;
    }

    /**
     * The cluster with only its visible members and interests, or null when fewer than two members or no interest remain.
     *
     * @param array<string, array{person: string, item: string}> $visible
     */
    private function trimmed(InterestCluster $cluster, array $visible): ?VisibleCluster
    {
        $edges = collect($cluster->basis_edge_ids)->map(fn (string $id) => $visible[$id] ?? null)->filter();
        $interests = $edges->groupBy('item')
            ->filter(fn (Collection $byItem) => $byItem->pluck('person')->unique()->count() >= 2)
            ->keys()->map(fn ($id) => (string) $id)->all();
        $members = $edges->whereIn('item', $interests)->pluck('person')->unique()->all();

        if (count($members) < 2 || $interests === []) {
            return null;
        }

        return new VisibleCluster(
            id: $cluster->id,
            members: array_values(array_filter($cluster->members, fn (array $member) => in_array($member['id'], $members, true))),
            interests: array_values(array_filter($cluster->interests, fn (array $interest) => in_array($interest['id'], $interests, true))),
            computedAt: $cluster->computed_at,
        );
    }
}
