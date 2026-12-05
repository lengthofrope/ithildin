<?php

namespace App\Graph;

use App\Imports\NameNormaliser;
use App\Models\MergeCandidate;
use App\Models\Realm;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Looks for duplicates in a realm: pairs of nodes of one label that share a normalised name or alias become merge candidates, and relationship types with few valid edges are listed as hints at typos or near synonyms.
 */
class DuplicateCheck
{
    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param NameNormaliser $normaliser the form names are compared in
     * @param Ontology $ontology the labels and relationship types
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly NameNormaliser $normaliser,
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * Store the pairs of the realm that are not decided yet and drop open pairs that no longer match; return the number of new pairs.
     */
    public function run(Realm $realm): int
    {
        $found = $this->pairs($realm);
        $decided = MergeCandidate::query()->where('realm_id', $realm->id)->where('status', '!=', MergeCandidate::OPEN)->get(['node_a_id', 'node_b_id'])
            ->mapWithKeys(fn (MergeCandidate $candidate) => ["{$candidate->node_a_id}|{$candidate->node_b_id}" => true]);
        $created = 0;

        foreach ($found as $key => $pair) {
            if ($decided->has($key)) {
                continue;
            }

            $candidate = MergeCandidate::query()->firstOrCreate(
                ['realm_id' => $realm->id, 'node_a_id' => $pair['a']['id'], 'node_b_id' => $pair['b']['id']],
                ['label' => $pair['label'], 'name_a' => $pair['a']['name'], 'name_b' => $pair['b']['name'], 'reason' => $pair['reason']],
            );
            $created += $candidate->wasRecentlyCreated ? 1 : 0;
        }

        MergeCandidate::query()->where('realm_id', $realm->id)->where('status', MergeCandidate::OPEN)
            ->get()->reject(fn (MergeCandidate $candidate) => isset($found["{$candidate->node_a_id}|{$candidate->node_b_id}"]))
            ->each->delete();

        return $created;
    }

    /**
     * The relationship types of the realm with fewer valid edges than `ithildin.duplicates.rare_type_threshold`, keyed by type, rarest first; a type without any edge is not listed.
     *
     * @return array<string, int>
     */
    public function rareTypes(Realm $realm): array
    {
        $rows = $this->connection->client()->run(
            'MATCH ()-[r {realm_id: $realmId}]->() WHERE type(r) IN $types AND (r.valid_from IS NULL OR r.valid_from <= datetime($now)) AND (r.valid_to IS NULL OR r.valid_to > datetime($now)) '
            .'WITH type(r) AS type, count(r) AS edges WHERE edges < $threshold RETURN type, edges ORDER BY edges, type',
            [
                'realmId' => $realm->id,
                'types' => array_values(array_diff($this->ontology->relationshipTypes(), ['MENTIONED_IN'])),
                'now' => Carbon::now()->format(DateTimeInterface::RFC3339_EXTENDED),
                'threshold' => (int) config('ithildin.duplicates.rare_type_threshold'),
            ],
        );
        $types = [];

        foreach ($rows as $row) {
            $types[$row->get('type')] = (int) $row->get('edges');
        }

        return $types;
    }

    /**
     * Every pair of entity nodes of one label with an equal normalised name or a shared alias, keyed "nodeA|nodeB" with the lower id first.
     *
     * @return array<string, array{label: string, reason: string, a: array{id: string, name: string}, b: array{id: string, name: string}}>
     */
    private function pairs(Realm $realm): array
    {
        $rows = $this->connection->client()->run(
            'MATCH (n {realm_id: $realmId}) WHERE labels(n)[0] IN $labels AND coalesce(n.name, n.title) IS NOT NULL '
            .'RETURN n.id AS id, labels(n)[0] AS label, coalesce(n.name, n.title) AS name, coalesce(n.aliases, []) AS aliases ORDER BY id',
            ['realmId' => $realm->id, 'labels' => array_values(array_filter($this->ontology->labels(), fn (string $label) => $label !== 'Note'))],
        );
        $byTerm = [];

        foreach ($rows as $row) {
            $node = ['id' => $row->get('id'), 'name' => (string) $row->get('name')];
            $name = $this->normaliser->normalise($node['name']);
            $aliases = array_unique(array_filter(array_map($this->normaliser->normalise(...), $row->get('aliases')->toArray()), fn (string $term) => $term !== ''));

            foreach (array_unique([$name, ...$aliases]) as $term) {
                if ($term !== '') {
                    $byTerm[$row->get('label')][$term][$node['id']] = [...$node, 'is_name' => $term === $name];
                }
            }
        }

        $pairs = [];

        foreach ($byTerm as $label => $terms) {
            foreach ($terms as $nodes) {
                $ids = array_keys($nodes);
                sort($ids);

                foreach ($ids as $i => $first) {
                    foreach (array_slice($ids, $i + 1) as $second) {
                        $key = "{$first}|{$second}";
                        $reason = $nodes[$first]['is_name'] && $nodes[$second]['is_name'] ? 'Equal names' : 'Shared alias';
                        $pairs[$key] ??= ['label' => $label, 'reason' => $reason, 'a' => ['id' => $first, 'name' => $nodes[$first]['name']], 'b' => ['id' => $second, 'name' => $nodes[$second]['name']]];
                    }
                }
            }
        }

        return $pairs;
    }
}
