<?php

namespace App\Extraction;

use App\Graph\Neo4jConnection;
use App\Models\Note;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;

/**
 * Finds existing entities whose names or aliases appear in a note, through the fulltext index, limited to what the note's author may see in the note's realm through edges valid now.
 */
class CandidateLookup
{
    public const LIMIT = 20;

    private const MAX_TERMS = 64;

    private const INDEX = 'entity_names';

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the single rule for what a user may see
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * The best scoring candidates for the words of the note, at most twenty.
     *
     * @return list<array{id: string, label: string, name: string}>
     */
    public function lookup(Note $note): array
    {
        $query = $this->query($note->text);

        if ($query === null) {
            return [];
        }

        $visible = $this->permissions->visibleNode($note->author, $note->realm, 'n', Validity::now());
        $rows = $this->connection->client()->run(
            'CALL db.index.fulltext.queryNodes($index, $query) YIELD node, score '
            ."WITH node AS n, score WHERE {$visible->where} "
            .'RETURN n.id AS id, labels(n)[0] AS label, coalesce(n.name, n.title) AS name '
            .'ORDER BY score DESC, n.id LIMIT $limit',
            [...$visible->parameters, 'index' => self::INDEX, 'query' => $query, 'limit' => self::LIMIT],
        );

        $candidates = [];

        foreach ($rows as $row) {
            $candidates[] = ['id' => $row->get('id'), 'label' => $row->get('label'), 'name' => (string) $row->get('name')];
        }

        return $candidates;
    }

    /**
     * A Lucene query that ORs the distinct words of the text, each quoted so no word is read as syntax; null when the text has no words.
     */
    private function query(string $text): ?string
    {
        preg_match_all('/[\p{L}\p{N}]{2,}/u', mb_strtolower($text), $matches);
        $terms = array_slice(array_values(array_unique($matches[0])), 0, self::MAX_TERMS);

        if ($terms === []) {
            return null;
        }

        return implode(' OR ', array_map(fn (string $term): string => '"'.$term.'"', $terms));
    }
}
