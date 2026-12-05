<?php

namespace App\Graph;

use App\Models\Realm;
use App\Models\User;
use App\Permissions\PermissionFilter;

/**
 * Finds the nodes of one label, or of any entity label, in a realm by what a user types, through the fulltext index on names and aliases, limited to what the user may see.
 */
class NodeSearch
{
    public const LIMIT = 20;

    private const INDEX = 'entity_names';

    private const MAX_TERMS = 8;

    private const NOTE_LABEL = 'Note';

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param Ontology $ontology the only reader of the ontology config
     * @param PermissionFilter $permissions the single rule for what a user may see
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly Ontology $ontology,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * The best scoring visible nodes of the label whose name or alias starts with every typed word, at most twenty.
     *
     * @return list<array{id: string, label: string, name: string}>
     *
     * @throws UnknownOntologyType when the label is not in the ontology
     */
    public function search(User $user, Realm $realm, string $label, string $typed): array
    {
        $this->ontology->assertLabel($label);
        $query = $this->query($typed);

        if ($query === null) {
            return [];
        }

        $visible = $this->permissions->visibleNode($user, $realm, 'n');
        $rows = $this->connection->client()->run(
            'CALL db.index.fulltext.queryNodes($index, $query) YIELD node, score '
            .sprintf('WITH node AS n, score WHERE n:`%s` AND %s ', str_replace('`', '``', $label), $visible->where)
            .'RETURN n.id AS id, coalesce(n.name, n.title) AS name '
            .'ORDER BY score DESC, n.id LIMIT $limit',
            [...$visible->parameters, 'index' => self::INDEX, 'query' => $query, 'limit' => self::LIMIT],
        );

        $nodes = [];

        foreach ($rows as $row) {
            $nodes[] = ['id' => $row->get('id'), 'label' => $label, 'name' => (string) $row->get('name')];
        }

        return $nodes;
    }

    /**
     * The best scoring visible nodes of any entity label whose name or alias starts with every typed word, at most twenty, with their aliases and origin (default `user`).
     *
     * @return list<array{id: string, label: string, name: string, aliases: list<string>, origin: string}>
     */
    public function anyLabel(User $user, Realm $realm, string $typed): array
    {
        $query = $this->query($typed);

        if ($query === null) {
            return [];
        }

        $labels = array_values(array_diff($this->ontology->labels(), [self::NOTE_LABEL]));
        $visible = $this->permissions->visibleNode($user, $realm, 'n');
        $rows = $this->connection->client()->run(
            'CALL db.index.fulltext.queryNodes($index, $query) YIELD node, score '
            .sprintf('WITH node AS n, score WHERE ANY(label IN labels(n) WHERE label IN $labels) AND %s ', $visible->where)
            .'RETURN n.id AS id, [label IN labels(n) WHERE label IN $labels][0] AS label, coalesce(n.name, n.title) AS name, '
            ."coalesce(n.aliases, []) AS aliases, coalesce(n.origin, 'user') AS origin "
            .'ORDER BY score DESC, n.id LIMIT $limit',
            [...$visible->parameters, 'index' => self::INDEX, 'query' => $query, 'labels' => $labels, 'limit' => self::LIMIT],
        );

        $nodes = [];

        foreach ($rows as $row) {
            $nodes[] = [
                'id' => $row->get('id'),
                'label' => $row->get('label'),
                'name' => (string) $row->get('name'),
                'aliases' => array_values(array_map('strval', $row->get('aliases')->toArray())),
                'origin' => (string) $row->get('origin'),
            ];
        }

        return $nodes;
    }

    /**
     * A Lucene query that requires every typed word as a prefix; null when nothing searchable was typed.
     */
    private function query(string $typed): ?string
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($typed), $matches);
        $terms = array_slice($matches[0], 0, self::MAX_TERMS);

        return $terms === [] ? null : implode(' AND ', array_map(fn (string $term): string => $term.'*', $terms));
    }
}
