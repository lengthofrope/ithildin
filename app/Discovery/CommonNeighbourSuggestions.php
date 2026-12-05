<?php

namespace App\Discovery;

use App\Graph\Neo4jConnection;
use App\Models\DiscoverySuggestion;
use App\Models\Realm;
use App\Permissions\CypherCondition;
use App\Permissions\Validity;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Computes "you might both like" suggestions for a realm in plain Cypher: for every ordered pair of people A and B with at
 * least three shared taste neighbours, each item A likes that B has no taste edge to becomes a suggestion for B via A,
 * scored by the shared count. Only open, non-withdrawn, non-cross-realm edges of origin user in the realm count, so
 * enrichment never feeds a suggestion (ADR-027).
 */
class CommonNeighbourSuggestions
{
    public const MIN_SHARED = 3;

    public const MAX_PER_PERSON = 5;

    private const TASTE_TYPES = 'LIKES|WATCHED|LISTENS_TO|OWNS';

    private const ITEM_LABELS = ['Work', 'Artist', 'Genre'];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     */
    public function __construct(private readonly Neo4jConnection $connection)
    {
    }

    /**
     * Replace the realm's stored suggestions with freshly computed ones in one transaction and return them.
     *
     * @return Collection<int, DiscoverySuggestion>
     */
    public function compute(Realm $realm): Collection
    {
        $found = $this->suggestions($realm);
        $computedAt = CarbonImmutable::now();

        return DB::transaction(function () use ($realm, $found, $computedAt): Collection {
            DiscoverySuggestion::query()->where('realm_id', $realm->id)->delete();

            return $found->map(fn (array $suggestion) => DiscoverySuggestion::query()->create([
                'realm_id' => $realm->id,
                'for_person_id' => $suggestion['for'],
                'via_person_id' => $suggestion['via'],
                'item_node_id' => $suggestion['item'],
                'score' => $suggestion['score'],
                'basis_edge_ids' => $suggestion['basis'],
                'computed_at' => $computedAt,
            ]));
        });
    }

    /**
     * The suggestions of the realm: one per person and item (the best via person), at most {@see MAX_PER_PERSON} per
     * person, highest score first, ties by item id and via person id.
     *
     * @return Collection<int, array{for: string, via: string, item: string, score: int, basis: list<string>}>
     */
    private function suggestions(Realm $realm): Collection
    {
        return $this->candidates($realm)
            ->sortBy([['for', 'asc'], ['score', 'desc'], ['item', 'asc'], ['via', 'asc']])
            ->unique(fn (array $candidate) => "{$candidate['for']}|{$candidate['item']}")
            ->groupBy('for')
            ->flatMap(fn (Collection $perPerson) => $perPerson->take(self::MAX_PER_PERSON))
            ->values();
    }

    /**
     * Every suggestion the realm's graph supports, before deduplication and the per-person limit.
     *
     * @return Collection<int, array{for: string, via: string, item: string, score: int, basis: list<string>}>
     */
    private function candidates(Realm $realm): Collection
    {
        $types = self::TASTE_TYPES;
        $sharedA = $this->counted('ra');
        $sharedB = $this->counted('rb');
        $liked = $this->counted('l');
        $known = $this->counted('t');

        $rows = $this->connection->client()->run(
            "MATCH (b:Person {realm_id: \$realm})-[rb:{$types}]->(x)<-[ra:{$types}]-(a:Person {realm_id: \$realm})
            WHERE a <> b AND x.realm_id = \$realm AND any(label IN labels(x) WHERE label IN \$items)
              AND {$sharedA->where} AND {$sharedB->where}
            WITH b, a, x, collect(DISTINCT ra.id) + collect(DISTINCT rb.id) AS pairEdges
            WITH b, a, count(x) AS score, collect(pairEdges) AS nested
            WHERE score >= \$minShared
            WITH b, a, score, reduce(ids = [], edges IN nested | ids + edges) AS sharedEdges
            MATCH (a)-[l:LIKES]->(item)
            WHERE item.realm_id = \$realm AND any(label IN labels(item) WHERE label IN \$items) AND {$liked->where}
              AND NOT EXISTS { MATCH (b)-[t:{$types}|DISLIKES]->(item) WHERE {$known->where} }
            WITH b, a, item, score, sharedEdges, collect(l.id) AS likedEdges
            RETURN b.id AS for, a.id AS via, item.id AS item, score, sharedEdges + likedEdges AS basis",
            [
                ...$sharedA->parameters,
                'realm' => $realm->id,
                'items' => self::ITEM_LABELS,
                'minShared' => self::MIN_SHARED,
                'origin' => 'user',
            ],
        );

        return collect($rows)->map(fn ($row) => [
            'for' => $row->get('for'),
            'via' => $row->get('via'),
            'item' => $row->get('item'),
            'score' => $row->get('score'),
            'basis' => collect($row->get('basis'))->values()->all(),
        ]);
    }

    /**
     * The condition for an edge that counts: in the realm, origin user, not withdrawn, not cross-realm, and valid now.
     */
    private function counted(string $alias): CypherCondition
    {
        $valid = Validity::now()->cypher($alias);

        return new CypherCondition(
            "({$alias}.realm_id = \$realm AND {$alias}.origin = \$origin AND {$alias}.withdrawn_at IS NULL AND {$alias}.linked_realm_id IS NULL AND {$valid->where})",
            $valid->parameters,
        );
    }
}
