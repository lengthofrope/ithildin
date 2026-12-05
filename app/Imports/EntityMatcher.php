<?php

namespace App\Imports;

use App\Graph\Neo4jConnection;
use App\Graph\Ontology;
use Laudis\Neo4j\Types\CypherList;

/**
 * Matches an imported entity to the existing nodes of its label in the realm: by external id first, then by normalised name or alias.
 */
class EntityMatcher
{
    /**
     * @var array<string, array{byName: array<string, list<array{id: string, name: string, aliases: list<string>, external_ids: list<string>}>>, byExternalId: array<string, list<array{id: string, name: string, aliases: list<string>, external_ids: list<string>}>>}>
     */
    private array $indexes = [];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param Ontology $ontology the only reader of the ontology config
     * @param NameNormaliser $normaliser the form names are compared in
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly Ontology $ontology,
        private readonly NameNormaliser $normaliser,
    ) {
    }

    /**
     * Drop the nodes read so far, so the next match reads the graph again.
     */
    public function forget(): void
    {
        $this->indexes = [];
    }

    /**
     * Match the entity; the realm's nodes of the label are read once per matcher.
     *
     * @param array<string, string> $externalIds external ids keyed by source
     */
    public function match(int $realmId, string $label, string $name, array $externalIds): EntityMatch
    {
        $index = $this->index($realmId, $label);
        $keys = $this->externalKeys($externalIds);

        $byExternalId = $this->unique(array_merge(...array_map(fn (string $key) => $index['byExternalId'][$key] ?? [], $keys)));

        if ($byExternalId !== []) {
            return new EntityMatch(count($byExternalId) === 1 ? MatchStatus::Matched : MatchStatus::Conflict, $byExternalId);
        }

        $byName = $index['byName'][$this->normaliser->normalise($name)] ?? [];

        if ($byName === []) {
            return new EntityMatch(MatchStatus::New);
        }

        $clash = count($byName) > 1 || $this->hasOtherExternalId($byName[0], $externalIds);

        return new EntityMatch($clash ? MatchStatus::Conflict : MatchStatus::Matched, $byName);
    }

    /**
     * The external ids as stored on nodes: "source:value".
     *
     * @param array<string, string> $externalIds
     * @return list<string>
     */
    public function externalKeys(array $externalIds): array
    {
        $keys = [];

        foreach ($externalIds as $source => $value) {
            $keys[] = $source.':'.$value;
        }

        return $keys;
    }

    /**
     * Whether the candidate carries an external id of one of the entity's sources with another value.
     *
     * @param array{external_ids: list<string>} $candidate
     * @param array<string, string> $externalIds
     */
    private function hasOtherExternalId(array $candidate, array $externalIds): bool
    {
        foreach ($candidate['external_ids'] as $key) {
            [$source, $value] = array_pad(explode(':', $key, 2), 2, '');

            if (isset($externalIds[$source]) && $externalIds[$source] !== $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop repeated candidates, keeping the first.
     *
     * @param list<array{id: string, name: string, aliases: list<string>, external_ids: list<string>}> $candidates
     * @return list<array{id: string, name: string, aliases: list<string>, external_ids: list<string>}>
     */
    private function unique(array $candidates): array
    {
        $unique = [];

        foreach ($candidates as $candidate) {
            $unique[$candidate['id']] ??= $candidate;
        }

        return array_values($unique);
    }

    /**
     * Read the realm's nodes of the label once and index them by normalised name, alias and external id.
     *
     * @return array{byName: array<string, list<array{id: string, name: string, aliases: list<string>, external_ids: list<string>}>>, byExternalId: array<string, list<array{id: string, name: string, aliases: list<string>, external_ids: list<string>}>>}
     */
    private function index(int $realmId, string $label): array
    {
        $cacheKey = $realmId.'|'.$label;

        if (isset($this->indexes[$cacheKey])) {
            return $this->indexes[$cacheKey];
        }

        $index = ['byName' => [], 'byExternalId' => []];
        $rows = $this->connection->client()->run(
            sprintf('MATCH (n:`%s`) WHERE n.realm_id = $realmId RETURN n.id AS id, n[$naming] AS name, n.aliases AS aliases, n.external_ids AS external_ids ORDER BY n.id', str_replace('`', '``', $label)),
            ['realmId' => $realmId, 'naming' => $this->ontology->namingProperty($label)],
        );

        foreach ($rows as $row) {
            $candidate = [
                'id' => $row->get('id'),
                'name' => (string) $row->get('name'),
                'aliases' => $this->strings($row->get('aliases')),
                'external_ids' => $this->strings($row->get('external_ids')),
            ];

            $names = array_unique(array_map($this->normaliser->normalise(...), [$candidate['name'], ...$candidate['aliases']]));

            foreach ($names as $normalised) {
                $index['byName'][$normalised][] = $candidate;
            }

            foreach ($candidate['external_ids'] as $key) {
                $index['byExternalId'][$key][] = $candidate;
            }
        }

        return $this->indexes[$cacheKey] = $index;
    }

    /**
     * A stored list property as a list of strings; a missing property is an empty list.
     *
     * @return list<string>
     */
    private function strings(mixed $value): array
    {
        $items = $value instanceof CypherList ? $value->toArray() : (array) ($value ?? []);

        return array_values(array_map('strval', $items));
    }
}
