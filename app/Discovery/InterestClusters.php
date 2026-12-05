<?php

namespace App\Discovery;

use App\Graph\Neo4jConnection;
use App\Models\InterestCluster;
use App\Models\Realm;
use App\Permissions\Validity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Groups the people of a realm by the interests they share, in plain Cypher plus own label propagation (ADR-027): a Cypher
 * projection weighs every pair of people by their shared interests, {@see LabelPropagation} groups them, and every group of
 * at least two people keeps the interests linked to at least two of its members. Interests are open, non-withdrawn,
 * non-cross-realm edges of origin user: `LIKES`, `WATCHED`, `LISTENS_TO` and `OWNS` into a `Work`, `Artist` or `Genre`, and
 * `DOES` into an `Activity`.
 */
class InterestClusters
{
    private const TASTE_TYPES = ['LIKES', 'WATCHED', 'LISTENS_TO', 'OWNS'];

    private const TASTE_LABELS = ['Work', 'Artist', 'Genre'];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param LabelPropagation $propagation the grouping of the weighted person graph
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly LabelPropagation $propagation,
    ) {
    }

    /**
     * Compute the realm's clusters and replace its stored clusters with them in one transaction; largest cluster first.
     *
     * @return Collection<int, InterestCluster>
     */
    public function compute(Realm $realm): Collection
    {
        $computedAt = CarbonImmutable::now();
        $groups = $this->propagation->groups($this->projection($realm, $computedAt));
        $edges = $groups === [] ? [] : $this->interestEdges($realm, array_merge(...$groups), $computedAt);
        $clusters = array_values(array_filter(array_map(fn (array $members) => $this->cluster($members, $edges), $groups)));

        return DB::transaction(function () use ($realm, $clusters, $computedAt) {
            InterestCluster::query()->where('realm_id', $realm->id)->delete();

            return collect($clusters)->map(fn (array $cluster) => InterestCluster::query()->create([
                ...$cluster,
                'realm_id' => $realm->id,
                'computed_at' => $computedAt,
            ]));
        });
    }

    /**
     * Every pair of people of the realm with at least one shared interest, weighted by the number of shared interests.
     *
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private function projection(Realm $realm, CarbonImmutable $at): array
    {
        [$first, $parameters] = $this->interestCondition('ra', 'i', $realm, $at);
        [$second] = $this->interestCondition('rb', 'i', $realm, $at);

        $rows = $this->connection->client()->run(
            "MATCH (a:Person {realm_id: \$realmId})-[ra]->(i {realm_id: \$realmId})<-[rb]-(b:Person {realm_id: \$realmId}) WHERE a.id < b.id AND {$first} AND {$second} "
            .'RETURN a.id AS a, b.id AS b, count(DISTINCT i) AS weight',
            $parameters,
        );

        return collect($rows)->map(fn ($row) => [(string) $row->get('a'), (string) $row->get('b'), (int) $row->get('weight')])->all();
    }

    /**
     * The interest edges of the given people, with the names and labels of both ends.
     *
     * @param list<string> $people
     * @return list<array{person: string, person_name: string, item: string, label: string, name: string, edge: string}>
     */
    private function interestEdges(Realm $realm, array $people, CarbonImmutable $at): array
    {
        [$condition, $parameters] = $this->interestCondition('r', 'i', $realm, $at);

        $rows = $this->connection->client()->run(
            "MATCH (p:Person {realm_id: \$realmId})-[r]->(i {realm_id: \$realmId}) WHERE p.id IN \$people AND {$condition} "
            .'RETURN p.id AS person, p.name AS person_name, i.id AS item, labels(i)[0] AS label, coalesce(i.name, i.title) AS name, r.id AS edge',
            [...$parameters, 'people' => $people],
        );

        return collect($rows)->map(fn ($row) => [
            'person' => (string) $row->get('person'),
            'person_name' => (string) $row->get('person_name'),
            'item' => (string) $row->get('item'),
            'label' => (string) $row->get('label'),
            'name' => (string) $row->get('name'),
            'edge' => (string) $row->get('edge'),
        ])->all();
    }

    /**
     * The cluster of a group: its members, the interests at least two of them share and the edges from members to those
     * interests, or null when fewer than two people or no shared interest remain.
     *
     * @param list<string> $members
     * @param list<array{person: string, person_name: string, item: string, label: string, name: string, edge: string}> $edges
     * @return array{members: list<array{id: string, name: string}>, interests: list<array{id: string, label: string, name: string}>, basis_edge_ids: list<string>}|null
     */
    private function cluster(array $members, array $edges): ?array
    {
        $own = array_values(array_filter($edges, fn (array $edge) => in_array($edge['person'], $members, true)));
        $shared = collect($own)->groupBy('item')->filter(fn (Collection $byItem) => $byItem->pluck('person')->unique()->count() >= 2);

        if (count($members) < 2 || $shared->isEmpty()) {
            return null;
        }

        $basis = $shared->flatten(1);

        return [
            'members' => $basis->map(fn (array $edge) => ['id' => $edge['person'], 'name' => $edge['person_name']])
                ->unique('id')->sortBy('id', SORT_STRING)->values()->all(),
            'interests' => $basis->map(fn (array $edge) => ['id' => $edge['item'], 'label' => $edge['label'], 'name' => $edge['name']])
                ->unique('id')->sortBy('id', SORT_STRING)->values()->all(),
            'basis_edge_ids' => $basis->pluck('edge')->unique()->sort(SORT_STRING)->values()->all(),
        ];
    }

    /**
     * The condition that makes the edge alias an interest edge into the item alias at the moment, with its parameters.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function interestCondition(string $edge, string $item, Realm $realm, CarbonImmutable $at): array
    {
        $validity = Validity::at($at)->cypher($edge);

        return [
            "({$edge}.realm_id = \$realmId AND {$edge}.origin = \$userOrigin AND {$edge}.withdrawn_at IS NULL AND {$edge}.linked_realm_id IS NULL AND {$validity->where}"
            ." AND ((type({$edge}) IN \$tasteTypes AND any(label IN labels({$item}) WHERE label IN \$tasteLabels)) OR (type({$edge}) = 'DOES' AND {$item}:Activity)))",
            [
                ...$validity->parameters,
                'realmId' => $realm->id,
                'userOrigin' => 'user',
                'tasteTypes' => self::TASTE_TYPES,
                'tasteLabels' => self::TASTE_LABELS,
            ],
        ];
    }
}
