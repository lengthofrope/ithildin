<?php

namespace App\Graph;

/**
 * Applies the Neo4j constraints and indexes the ontology implies (node ids, realms, edge ids, entity names); safe to run any number of times.
 */
class GraphSchema
{
    private const FULLTEXT_INDEX = 'entity_names';

    private const FULLTEXT_PROPERTIES = ['name', 'title', 'aliases'];

    private const NOTE_LABEL = 'Note';

    /**
     * @param Neo4jConnection $connection The Neo4j client binding.
     * @param Ontology $ontology The ontology that decides which labels get a schema.
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * Create what is missing and return a description of each thing created or rebuilt.
     *
     * @return list<string>
     */
    public function apply(): array
    {
        $existing = $this->existingNames();
        $created = [];

        foreach ($this->ontology->labels() as $label) {
            $constraint = "{$label}_id_unique";
            $index = "{$label}_realm_id";

            if (! isset($existing[$constraint])) {
                $this->run("CREATE CONSTRAINT {$this->quote($constraint)} IF NOT EXISTS FOR (n:{$this->quote($label)}) REQUIRE n.id IS UNIQUE");
                $created[] = $constraint;
            }

            if (! isset($existing[$index])) {
                $this->run("CREATE INDEX {$this->quote($index)} IF NOT EXISTS FOR (n:{$this->quote($label)}) ON (n.realm_id)");
                $created[] = $index;
            }
        }

        foreach ($this->ontology->relationshipTypes() as $type) {
            $index = "rel_{$type}_id";

            if (! isset($existing[$index])) {
                $this->run("CREATE INDEX {$this->quote($index)} IF NOT EXISTS FOR ()-[r:{$this->quote($type)}]-() ON (r.id)");
                $created[] = $index;
            }
        }

        $created = [...$created, ...$this->applyFulltext($existing)];

        return $created;
    }

    /**
     * Create the fulltext index, or rebuild it when the entity labels changed.
     *
     * @param array<string, list<string>> $existing
     *
     * @return list<string>
     */
    private function applyFulltext(array $existing): array
    {
        $labels = array_values(array_filter($this->ontology->labels(), fn (string $label) => $label !== self::NOTE_LABEL));
        $current = $existing[self::FULLTEXT_INDEX] ?? null;

        if ($current !== null) {
            sort($current);
            $wanted = $labels;
            sort($wanted);

            if ($current === $wanted) {
                return [];
            }

            $this->run('DROP INDEX '.self::FULLTEXT_INDEX);
        }

        $labelList = implode('|', array_map(fn (string $label) => $this->quote($label), $labels));
        $properties = implode(', ', array_map(fn (string $property) => "n.{$property}", self::FULLTEXT_PROPERTIES));
        $this->run('CREATE FULLTEXT INDEX '.self::FULLTEXT_INDEX." IF NOT EXISTS FOR (n:{$labelList}) ON EACH [{$properties}]");

        return [self::FULLTEXT_INDEX];
    }

    /**
     * Map every existing constraint and index name to its labels.
     *
     * @return array<string, list<string>>
     */
    private function existingNames(): array
    {
        $names = [];

        foreach ($this->connection->client()->run('SHOW CONSTRAINTS YIELD name, labelsOrTypes') as $row) {
            $names[$row->get('name')] = $row->get('labelsOrTypes')->toArray();
        }

        foreach ($this->connection->client()->run("SHOW INDEXES YIELD name, type, labelsOrTypes WHERE type <> 'LOOKUP'") as $row) {
            $names[$row->get('name')] = $row->get('labelsOrTypes')->toArray();
        }

        return $names;
    }

    /**
     * Run a schema statement.
     */
    private function run(string $cypher): void
    {
        $this->connection->client()->run($cypher);
    }

    /**
     * Quote an identifier for Cypher.
     */
    private function quote(string $identifier): string
    {
        return '`'.str_replace('`', '``', $identifier).'`';
    }
}
