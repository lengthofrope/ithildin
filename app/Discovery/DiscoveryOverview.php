<?php

namespace App\Discovery;

use App\Graph\Neo4jConnection;
use App\Models\DiscoverySuggestion;
use App\Models\Realm;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * What a viewer sees of the realm's discovery results: the visible suggestions with the names of their people and item,
 * the visible clusters, and when the job last computed them.
 */
class DiscoveryOverview
{
    /**
     * @param VisibleDiscovery $suggestions the suggestions whose basis edges the viewer may see
     * @param VisibleClusters $clusters the clusters trimmed to what the viewer may see
     * @param Neo4jConnection $connection the app's Neo4j client binding
     */
    public function __construct(
        private readonly VisibleDiscovery $suggestions,
        private readonly VisibleClusters $clusters,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * The viewer's visible suggestions and clusters, each limited to `$limit` when given (the highest-scoring suggestions first), with the newest computation time.
     *
     * @return array{
     *     suggestions: list<array{forId: string, forName: string, viaId: string, viaName: string, itemName: string, score: int}>,
     *     clusters: list<VisibleCluster>,
     *     computedAt: ?CarbonInterface
     * }
     */
    public function for(User $user, Realm $realm, ?int $limit = null): array
    {
        $suggestions = $this->suggestions->suggestions($user, $realm);
        $clusters = $this->clusters->clusters($user, $realm);

        if ($limit !== null) {
            $suggestions = $suggestions->sortByDesc('score')->take($limit)->values();
            $clusters = array_slice($clusters, 0, $limit);
        }

        $names = $this->names($realm, $suggestions->flatMap(fn (DiscoverySuggestion $s) => [$s->for_person_id, $s->via_person_id, $s->item_node_id])->unique()->values()->all());
        $computed = $suggestions->pluck('computed_at')->merge(array_map(fn (VisibleCluster $cluster) => $cluster->computedAt, $clusters))->filter()->max();

        return [
            'suggestions' => $suggestions->map(fn (DiscoverySuggestion $s) => [
                'forId' => $s->for_person_id,
                'forName' => $names[$s->for_person_id] ?? $s->for_person_id,
                'viaId' => $s->via_person_id,
                'viaName' => $names[$s->via_person_id] ?? $s->via_person_id,
                'itemName' => $names[$s->item_node_id] ?? $s->item_node_id,
                'score' => $s->score,
            ])->all(),
            'clusters' => $clusters,
            'computedAt' => $computed,
        ];
    }

    /**
     * The display names of the given node ids in the realm, keyed by id.
     *
     * @param list<string> $ids
     * @return array<string, string>
     */
    private function names(Realm $realm, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = $this->connection->client()->run(
            'MATCH (n) WHERE n.realm_id = $realm AND n.id IN $ids RETURN n.id AS id, coalesce(n.name, n.title) AS name',
            ['realm' => $realm->id, 'ids' => $ids],
        );

        return collect($rows)->filter(fn ($row) => $row->get('name') !== null)
            ->mapWithKeys(fn ($row) => [(string) $row->get('id') => (string) $row->get('name')])->all();
    }
}
