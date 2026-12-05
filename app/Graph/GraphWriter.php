<?php

namespace App\Graph;

use DateTimeInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Throwable;

/**
 * The single write path of the graph: validates a write against the ontology and the realm, then merges its nodes and its edges (on their deterministic ids) with provenance in one transaction.
 */
class GraphWriter
{
    private const NOTE_LABEL = 'Note';

    private const MENTIONED_IN = 'MENTIONED_IN';

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * Write the nodes and edges, all or nothing.
     *
     * @throws UnknownOntologyType when a label, property or relationship type is not in the ontology
     * @throws GraphWriteRefused when the write breaks a rule of the write path
     */
    public function write(GraphWrite $write): void
    {
        $this->writeAll([$write]);
    }

    /**
     * Write every write and apply every edge closure in order in one transaction, all or nothing; a later write sees the nodes an earlier one created.
     *
     * @param iterable<GraphWrite|EdgeClosure> $writes
     * @param (callable(TransactionInterface): void)|null $prepare runs first in the same transaction, so what it changes is rolled back with a failed write
     *
     * @throws UnknownOntologyType when a label, property or relationship type is not in the ontology
     * @throws GraphWriteRefused when a write breaks a rule of the write path or an edge cannot be closed
     */
    public function writeAll(iterable $writes, ?callable $prepare = null): void
    {
        $tx = $this->connection->client()->beginTransaction();

        try {
            if ($prepare !== null) {
                $prepare($tx);
            }

            foreach ($writes as $write) {
                $write instanceof EdgeClosure ? $this->closeIn($tx, $write) : $this->writeIn($tx, $write);
            }

            $tx->commit();
        } catch (Throwable $e) {
            if (! $tx->isFinished()) {
                $tx->rollback();
            }

            throw $e;
        }
    }

    /**
     * Validate one write and run its statements in the open transaction.
     */
    private function writeIn(TransactionInterface $tx, GraphWrite $write): void
    {
        $existing = $this->existingNodes($tx, $write);
        $labels = $this->labelsById($write, $existing);
        $edges = $this->validatedEdges($write, $labels);
        $this->assertNewNodesConnected($write, $existing);
        $this->assertMentionsAllowed($write, $labels);
        $this->assertNoteVisibility($write, $existing);

        $this->mergeNodes($tx, $write);
        $this->createEdges($tx, $write, $edges);

        if ($write->provenance->isNoteSourced()) {
            $this->mentionInNote($tx, $write);
        }
    }

    /**
     * Close one open edge of the realm in the open transaction: set `valid_to` and `closed_by_amendment` and nothing else.
     *
     * @throws GraphWriteRefused when the edge is unknown (outside a replay), of another realm, already closed or starts at or after the end
     */
    private function closeIn(TransactionInterface $tx, EdgeClosure $closure): void
    {
        $rows = $tx->run(
            'MATCH ()-[r]->() WHERE r.id = $id RETURN r.realm_id AS realm_id, r.valid_to IS NOT NULL AS closed, r.valid_from >= datetime($validTo) AS early LIMIT 1',
            ['id' => $closure->edgeId, 'validTo' => $closure->validTo->format(DateTimeInterface::RFC3339_EXTENDED)],
        );

        if ($rows->isEmpty()) {
            if ($closure->replay) {
                return;
            }

            throw new GraphWriteRefused("Edge {$closure->edgeId} is not in the graph.");
        }

        $edge = $rows->first();

        if ($edge->get('realm_id') !== $closure->realmId) {
            throw new GraphWriteRefused("Edge {$closure->edgeId} belongs to another realm than realm {$closure->realmId}.");
        }

        if ($edge->get('closed')) {
            throw new GraphWriteRefused("Edge {$closure->edgeId} is already closed.");
        }

        if ($edge->get('early') === true) {
            throw new GraphWriteRefused("Edge {$closure->edgeId} cannot end before or when it starts.");
        }

        $tx->run(
            'MATCH ()-[r]->() WHERE r.id = $id AND r.realm_id = $realmId SET r.valid_to = datetime($validTo), r.closed_by_amendment = $amendmentId',
            [
                'id' => $closure->edgeId,
                'realmId' => $closure->realmId,
                'validTo' => $closure->validTo->format(DateTimeInterface::RFC3339_EXTENDED),
                'amendmentId' => $closure->amendmentId,
            ],
        );
    }

    /**
     * Look up the label and realm of every node the write refers to that is already in the graph.
     *
     * @return array<string, array{label: string, realm_id: mixed, visibility: mixed}>
     */
    private function existingNodes(TransactionInterface $tx, GraphWrite $write): array
    {
        $ids = [...$write->touchedIds(), ...array_filter([$write->provenance->sourceNoteId])];

        $existing = [];

        foreach ($tx->run('MATCH (n) WHERE n.id IN $ids RETURN n.id AS id, labels(n) AS labels, n.realm_id AS realm_id, n.visibility AS visibility', ['ids' => $ids]) as $row) {
            $existing[$row->get('id')] = [
                'label' => $row->get('labels')->first(),
                'realm_id' => $row->get('realm_id'),
                'visibility' => $row->get('visibility'),
            ];
        }

        return $existing;
    }

    /**
     * Map every node id the write refers to onto its label.
     *
     * @param array<string, array{label: string, realm_id: mixed, visibility: mixed}> $existing
     * @return array<string, string>
     */
    private function labelsById(GraphWrite $write, array $existing): array
    {
        foreach ($existing as $id => $node) {
            if ($node['realm_id'] !== $write->realmId) {
                throw new GraphWriteRefused("Node {$id} belongs to another realm than realm {$write->realmId}.");
            }
        }

        $labels = array_map(fn (array $node) => $node['label'], $existing);

        foreach ($write->nodes as $node) {
            if ($node->label === self::NOTE_LABEL) {
                throw new GraphWriteRefused("Node {$node->id} is a Note; only the note pipeline writes Note nodes.");
            }

            $this->ontology->assertLabel($node->label);
            $this->ontology->assertProperties($node->label, $node->properties);
            $this->assertStorableValues($node);

            if (isset($labels[$node->id]) && $labels[$node->id] !== $node->label) {
                throw new GraphWriteRefused("Node {$node->id} is already a {$labels[$node->id]}, not a {$node->label}.");
            }

            $labels[$node->id] = $node->label;
        }

        return $labels;
    }

    /**
     * Refuse property values Neo4j cannot store: anything but a scalar, null or a list of scalars.
     */
    private function assertStorableValues(NodeWrite $node): void
    {
        foreach ($node->properties as $property => $value) {
            $storable = is_scalar($value) || $value === null
                || (is_array($value) && array_is_list($value) && array_filter($value, fn (mixed $item) => ! is_scalar($item)) === []);

            if (! $storable) {
                throw new GraphWriteRefused("Property {$property} of {$node->label} {$node->id} must be a scalar or a list of scalars.");
            }
        }
    }

    /**
     * Validate every edge and return it with its canonical type.
     *
     * @param array<string, string> $labels
     * @return list<array{id: string, type: string, from: string, to: string}>
     */
    private function validatedEdges(GraphWrite $write, array $labels): array
    {
        return array_map(function (EdgeWrite $edge) use ($write, $labels): array {
            foreach ([$edge->fromId, $edge->toId] as $id) {
                if (! isset($labels[$id])) {
                    throw new GraphWriteRefused("Edge {$edge->type} refers to node {$id}, which is neither in the write nor in the graph.");
                }
            }

            $type = $this->ontology->assertRelationship($edge->type, $labels[$edge->fromId], $labels[$edge->toId]);

            return [
                'id' => $edge->id($write->realmId, $write->provenance, $type),
                'type' => $type,
                'from' => $edge->fromId,
                'to' => $edge->toId,
            ];
        }, $write->edges);
    }

    /**
     * Refuse a node that is not in the graph yet and that no edge of the write connects, so the write never leaves an orphan; a note-sourced write connects every node it touches to the note through MENTIONED_IN, so only import-sourced writes need an edge for each new node.
     *
     * @param array<string, array{label: string, realm_id: mixed, visibility: mixed}> $existing
     */
    private function assertNewNodesConnected(GraphWrite $write, array $existing): void
    {
        if ($write->provenance->isNoteSourced()) {
            return;
        }

        $connected = array_flip($write->endpointIds());

        foreach ($write->nodes as $node) {
            if (! isset($existing[$node->id]) && ! isset($connected[$node->id])) {
                throw new GraphWriteRefused("New node {$node->id} is not connected by any edge of the write.");
            }
        }
    }

    /**
     * For a note-sourced write, check that the ontology allows MENTIONED_IN from every touched node to the note.
     *
     * @param array<string, string> $labels
     */
    private function assertMentionsAllowed(GraphWrite $write, array $labels): void
    {
        if (! $write->provenance->isNoteSourced()) {
            return;
        }

        foreach ($write->touchedIds() as $id) {
            $this->ontology->assertRelationship(self::MENTIONED_IN, $labels[$id], 'Note');
        }
    }

    /**
     * For a note-sourced write, refuse a visibility other than that of the note node already in the graph, as edges inherit the note's visibility.
     *
     * @param array<string, array{label: string, realm_id: mixed, visibility: mixed}> $existing
     */
    private function assertNoteVisibility(GraphWrite $write, array $existing): void
    {
        $note = $existing[$write->provenance->sourceNoteId ?? ''] ?? null;

        if ($note === null || $note['visibility'] === null || $note['visibility'] === $write->provenance->visibility->value) {
            return;
        }

        throw new GraphWriteRefused("The write's visibility {$write->provenance->visibility->value} differs from the visibility {$note['visibility']} of note {$write->provenance->sourceNoteId}.");
    }

    /**
     * Merge the write's nodes on id, one statement per label and mode; nodes an import creates remember its batch for undo, and create-only nodes never change an existing node.
     */
    private function mergeNodes(TransactionInterface $tx, GraphWrite $write): void
    {
        $groups = [];

        foreach ($write->nodes as $node) {
            $groups[$node->label][(int) $node->createOnly][] = ['id' => $node->id, 'properties' => $node->properties];
        }

        foreach ($groups as $label => $modes) {
            foreach ($modes as $createOnly => $nodes) {
                $tx->run(
                    sprintf(
                        'UNWIND $nodes AS node MERGE (n:%s {id: node.id}) ON CREATE SET n.realm_id = $realmId, n.created_by_batch = $batchId%s',
                        $this->identifier($label),
                        $createOnly ? ', n += node.properties' : ' SET n += node.properties',
                    ),
                    ['nodes' => $nodes, 'realmId' => $write->realmId, 'batchId' => $write->provenance->importBatchId],
                );
            }
        }
    }

    /**
     * Merge the validated edges on their ids with the write's provenance, one statement per type; an edge already in the graph keeps its properties, so writing a source again never reopens or rewrites a fact.
     *
     * @param list<array{id: string, type: string, from: string, to: string}> $edges
     */
    private function createEdges(TransactionInterface $tx, GraphWrite $write, array $edges): void
    {
        $byType = [];

        foreach ($edges as $edge) {
            $byType[$edge['type']][] = ['id' => $edge['id'], 'from' => $edge['from'], 'to' => $edge['to']];
        }

        foreach ($byType as $type => $pairs) {
            $tx->run(
                sprintf(
                    'UNWIND $pairs AS pair MATCH (a {id: pair.from, realm_id: $realmId}), (b {id: pair.to, realm_id: $realmId}) MERGE (a)-[r:%s {id: pair.id}]->(b) ON CREATE SET r = $provenance, r.id = pair.id, r.realm_id = $realmId, r.valid_from = datetime($provenance.valid_from), r.valid_to = CASE WHEN $provenance.valid_to IS NULL THEN null ELSE datetime($provenance.valid_to) END',
                    $this->identifier($type),
                ),
                ['pairs' => $pairs, 'provenance' => $write->provenance->edgeProperties(), 'realmId' => $write->realmId],
            );
        }
    }

    /**
     * Link every touched node to the source note with MENTIONED_IN, once per node and note, creating the note node in the realm when the graph does not hold it yet; each mention gets its deterministic id, also one written before edges had ids.
     */
    private function mentionInNote(TransactionInterface $tx, GraphWrite $write): void
    {
        $provenance = $write->provenance;
        $mentions = array_map(
            fn (string $id) => ['node' => $id, 'id' => EdgeWrite::idOf($write->realmId, 'note', $provenance->sourceNoteId, self::MENTIONED_IN, $id, $provenance->sourceNoteId)],
            $write->touchedIds(),
        );

        $tx->run(
            <<<'CYPHER'
                MERGE (note:Note {id: $noteId})
                ON CREATE SET note.realm_id = $realmId, note.author_id = $authorId, note.visibility = $visibility
                WITH note
                UNWIND $mentions AS mention
                MATCH (n {id: mention.node, realm_id: $realmId})
                MERGE (n)-[m:MENTIONED_IN {source_note_id: $noteId}]->(note)
                ON CREATE SET m = $provenance, m.realm_id = $realmId, m.valid_from = datetime($provenance.valid_from)
                SET m.id = coalesce(m.id, mention.id)
                CYPHER,
            [
                'noteId' => $provenance->sourceNoteId,
                'realmId' => $write->realmId,
                'authorId' => $provenance->authorId,
                'visibility' => $provenance->visibility->value,
                'mentions' => $mentions,
                'provenance' => array_diff_key($provenance->edgeProperties(), ['valid_to' => true]),
            ],
        );
    }

    /**
     * Quote an ontology label or type for the query text.
     */
    private function identifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
