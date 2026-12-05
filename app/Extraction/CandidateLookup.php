<?php

namespace App\Extraction;

use App\Graph\Neo4jConnection;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\Models\Note;
use App\Permissions\PermissionFilter;
use App\Permissions\Validity;
use App\Realms\PersonLinks;

/**
 * Finds the existing entities a note may refer to, limited to what the note's author may see in the note's realm through edges valid now:
 * the author's linked person, the people relational terms reach through the author's family edges, and fulltext plus exact-cosine name
 * matches merged by reciprocal rank fusion (ADR-019).
 */
class CandidateLookup
{
    public const LIMIT = 20;

    private const MAX_TERMS = 64;

    private const INDEX = 'entity_names';

    private const RRF_K = 60;

    private const GRAPH_SCORE = 1.0;

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param PermissionFilter $permissions the single rule for what a user may see
     * @param ModelClientFactory $models the single entry point for model clients
     * @param PersonLinks $people which person node describes a member
     * @param RelationalTerms $relations the relational terms of a note
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly PermissionFilter $permissions,
        private readonly ModelClientFactory $models,
        private readonly PersonLinks $people,
        private readonly RelationalTerms $relations,
    ) {
    }

    /**
     * The candidates for the note, at most twenty, each once: the author's person (role `author`), then relational matches (role `relation`,
     * with the phrase, whether it matched more than one person and, when it did, the people of that phrase as options), then name matches
     * (role `name`) best first. Author and relational candidates come from the graph and score 1; name candidates carry their fused rank score.
     * Options are built per phrase before the dedup, so a person reached by two phrases still appears in the options of both.
     *
     * @return list<array{id: string, label: string, name: string, score: float, role: string, phrase: string|null, ambiguous: bool, options: list<array{id: string, label: string, name: string}>|null}>
     *
     * @throws ModelCallFailed when the note cannot be embedded, so the extraction can be retried
     */
    public function lookup(Note $note): array
    {
        $person = $this->authorPerson($note);
        $candidates = $person === null ? [] : [$this->candidate($person, self::GRAPH_SCORE, 'author')];

        if ($person !== null) {
            array_push($candidates, ...$this->relational($note, $person['id']));
        }

        array_push($candidates, ...$this->byName($note));

        $unique = [];

        foreach ($candidates as $candidate) {
            $unique[$candidate['id']] ??= $candidate;
        }

        return array_slice(array_values($unique), 0, self::LIMIT);
    }

    /**
     * The person node linked to the note's author in the note's realm, or null when there is no link or the node is not a person of the realm.
     *
     * @return array{id: string, label: string, name: string}|null
     */
    private function authorPerson(Note $note): ?array
    {
        $id = $this->people->personOf($note->author, $note->realm);

        if ($id === null) {
            return null;
        }

        $rows = $this->connection->client()->run(
            'MATCH (n:Person {id: $id, realm_id: $realmId}) RETURN n.id AS id, n.name AS name LIMIT 1',
            ['id' => $id, 'realmId' => $note->realm_id],
        );

        return $rows->isEmpty() ? null : ['id' => $rows->first()->get('id'), 'label' => 'Person', 'name' => (string) $rows->first()->get('name')];
    }

    /**
     * The people each relational term of the note reaches from the author's person through a family edge the author may see now;
     * the candidates of a term that reaches several people are marked ambiguous and carry all of that term's people as options.
     *
     * @return list<array{id: string, label: string, name: string, score: float, role: string, phrase: string|null, ambiguous: bool, options: list<array{id: string, label: string, name: string}>|null}>
     */
    private function relational(Note $note, string $personId): array
    {
        $candidates = [];

        foreach ($this->relations->in($note->text) as $term) {
            $edge = $this->permissions->cypher($note->author, $note->realm, 'r', Validity::now());
            $pattern = match ($term['direction']) {
                'in' => "(p)<-[r:`{$term['type']}`]-(x)",
                'out' => "(p)-[r:`{$term['type']}`]->(x)",
                default => "(p)-[r:`{$term['type']}`]-(x)",
            };
            $rows = $this->connection->client()->run(
                "MATCH {$pattern} WHERE p.id = \$personId AND p.realm_id = \$realmId AND x.realm_id = \$realmId AND x.id <> p.id AND {$edge->where} "
                .'RETURN DISTINCT x.id AS id, labels(x)[0] AS label, coalesce(x.name, x.title) AS name ORDER BY name, id',
                [...$edge->parameters, 'personId' => $personId, 'realmId' => $note->realm_id],
            );
            $matches = $this->nodes($rows);
            $options = count($matches) > 1 ? $matches : null;

            foreach ($matches as $match) {
                $candidates[] = $this->candidate($match, self::GRAPH_SCORE, 'relation', $term['phrase'], $options);
            }
        }

        return $candidates;
    }

    /**
     * The fulltext and exact-cosine name matches merged by reciprocal rank fusion, best first, ties by id.
     *
     * @return list<array{id: string, label: string, name: string, score: float, role: string, phrase: string|null, ambiguous: bool, options: list<array{id: string, label: string, name: string}>|null}>
     *
     * @throws ModelCallFailed
     */
    private function byName(Note $note): array
    {
        $nodes = [];
        $scores = [];

        foreach ([$this->fulltext($note), $this->cosine($note)] as $ranking) {
            foreach ($ranking as $rank => $node) {
                $nodes[$node['id']] = $node;
                $scores[$node['id']] = ($scores[$node['id']] ?? 0.0) + 1 / (self::RRF_K + $rank + 1);
            }
        }

        uksort($scores, fn (string $a, string $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);

        return array_map(fn (string $id): array => $this->candidate($nodes[$id], $scores[$id], 'name'), array_keys($scores));
    }

    /**
     * The visible nodes whose names or aliases contain words of the note, best fulltext score first.
     *
     * @return list<array{id: string, label: string, name: string}>
     */
    private function fulltext(Note $note): array
    {
        $query = $this->query($note->text);

        if ($query === null) {
            return [];
        }

        $visible = $this->permissions->visibleNode($note->author, $note->realm, 'n', Validity::now());

        return $this->nodes($this->connection->client()->run(
            'CALL db.index.fulltext.queryNodes($index, $query) YIELD node, score '
            ."WITH node AS n, score WHERE {$visible->where} "
            .'RETURN n.id AS id, labels(n)[0] AS label, coalesce(n.name, n.title) AS name '
            .'ORDER BY score DESC, n.id LIMIT $limit',
            [...$visible->parameters, 'index' => self::INDEX, 'query' => $query, 'limit' => self::LIMIT],
        ));
    }

    /**
     * The visible nodes whose name embedding of the realm's current model is closest to the note's query embedding, positive cosine only;
     * none when the realm has no embeddings model.
     *
     * @return list<array{id: string, label: string, name: string}>
     *
     * @throws ModelCallFailed
     */
    private function cosine(Note $note): array
    {
        try {
            $client = $this->models->embeddings($note->realm);
        } catch (ModelNotConfigured|ModelCapabilityMissing) {
            return [];
        }

        $visible = $this->permissions->visibleNode($note->author, $note->realm, 'n', Validity::now());

        return $this->nodes($this->connection->client()->run(
            "MATCH (n) WHERE n.name_embedding_model_id = \$modelId AND {$visible->where} "
            .'WITH n, 2 * vector.similarity.cosine(n.name_embedding, $vector) - 1 AS score WHERE score > 0 '
            .'RETURN n.id AS id, labels(n)[0] AS label, coalesce(n.name, n.title) AS name '
            .'ORDER BY score DESC, n.id LIMIT $limit',
            [...$visible->parameters, 'modelId' => $client->model()->id, 'vector' => $client->embedQuery($note->text), 'limit' => self::LIMIT],
        ));
    }

    /**
     * The rows as id, label and name.
     *
     * @param iterable<\Laudis\Neo4j\Types\CypherMap<mixed>> $rows
     * @return list<array{id: string, label: string, name: string}>
     */
    private function nodes(iterable $rows): array
    {
        $nodes = [];

        foreach ($rows as $row) {
            $nodes[] = ['id' => $row->get('id'), 'label' => $row->get('label'), 'name' => (string) $row->get('name')];
        }

        return $nodes;
    }

    /**
     * A candidate from a node with its score, role and, for a relational match, its phrase and the options of an ambiguous phrase.
     *
     * @param array{id: string, label: string, name: string} $node
     * @param list<array{id: string, label: string, name: string}>|null $options
     * @return array{id: string, label: string, name: string, score: float, role: string, phrase: string|null, ambiguous: bool, options: list<array{id: string, label: string, name: string}>|null}
     */
    private function candidate(array $node, float $score, string $role, ?string $phrase = null, ?array $options = null): array
    {
        return [...$node, 'score' => $score, 'role' => $role, 'phrase' => $phrase, 'ambiguous' => $options !== null, 'options' => $options];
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
