<?php

namespace App\Graph;

use App\Extraction\EmbedEntityNames;
use App\Imports\NameNormaliser;
use App\RealmLinks\ActiveRealmLinks;
use DateTimeInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Laudis\Neo4j\Types\CypherList;
use Throwable;

/**
 * The single write path of the graph: validates a write against the ontology and the realm, then merges its nodes and its edges (on their deterministic ids) with provenance in one transaction.
 */
class GraphWriter
{
    private const NOTE_LABEL = 'Note';

    private const PERSON_LABEL = 'Person';

    private const MENTIONED_IN = 'MENTIONED_IN';

    private const SAME_AS = 'SAME_AS';

    /**
     * @var array<int, RealmRedirects> the redirects of every realm the running writeAll() call touched, keyed by realm id
     */
    private array $redirectsByRealm = [];

    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param Ontology $ontology the only reader of the ontology config
     * @param NodeRedirects $redirects where merged nodes of a realm live on
     * @param NameNormaliser $normaliser the form names are compared in
     * @param ActiveRealmLinks $realmLinks tells whether a realm link joins two realms
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
        private readonly Ontology $ontology,
        private readonly NodeRedirects $redirects,
        private readonly NameNormaliser $normaliser,
        private readonly ActiveRealmLinks $realmLinks,
    ) {
    }

    /**
     * Write the nodes and edges, all or nothing.
     *
     * @throws UnknownOntologyType when a label, property or relationship type is not in the ontology
     * @throws GraphWriteRefused when the write breaks a rule of the write path
     */
    public function write(GraphWrite|SameAsLink $write): void
    {
        $this->writeAll([$write]);
    }

    /**
     * Write every write and apply every amendment change in order in one transaction, all or nothing; a later write sees the nodes an earlier one created.
     * After the commit the name embedding of every realm whose names the writes may have changed is queued, and outside a replay EntitiesWritten is raised per realm and author for the nodes its written origin-user writes touched.
     *
     * @param iterable<GraphWrite|EdgeClosure|AliasAddition|NodeMergeChange|SameAsLink|SameAsClosure|EdgeHiding> $writes
     * @param (callable(TransactionInterface): void)|null $prepare runs first in the same transaction, so what it changes is rolled back with a failed write
     * @param bool $replay the writes rebuild the graph from its stored sources, so nothing is announced
     *
     * @throws UnknownOntologyType when a label, property or relationship type is not in the ontology
     * @throws GraphWriteRefused when a write breaks a rule of the write path, an edge cannot be closed or a SAME_AS has no active link between its realms
     */
    public function writeAll(iterable $writes, ?callable $prepare = null, bool $replay = false): void
    {
        $tx = $this->connection->client()->beginTransaction();
        $this->redirectsByRealm = [];
        $renamedRealms = [];
        $userNodes = [];

        try {
            if ($prepare !== null) {
                $prepare($tx);
            }

            foreach ($writes as $write) {
                if ($write instanceof GraphWrite || $write instanceof AliasAddition || $write instanceof NodeMergeChange) {
                    $renamedRealms[$write->realmId] = true;
                }

                match (true) {
                    $write instanceof EdgeClosure => $this->closeIn($tx, $write),
                    $write instanceof EdgeHiding => $this->hideIn($tx, $write),
                    $write instanceof SameAsLink => $this->sameAsIn($tx, $write),
                    $write instanceof SameAsClosure => $this->closeSameAsIn($tx, $write),
                    $write instanceof AliasAddition => $this->aliasIn($tx, $write),
                    $write instanceof NodeMergeChange => $this->foldIn($tx, $write),
                    default => $this->writeIn($tx, $write, $userNodes),
                };
            }

            $tx->commit();
        } catch (Throwable $e) {
            if (! $tx->isFinished()) {
                $tx->rollback();
            }

            throw $e;
        } finally {
            $this->redirectsByRealm = [];
        }

        foreach (array_keys($renamedRealms) as $realmId) {
            EmbedEntityNames::dispatch($realmId);
        }

        if (! $replay) {
            $this->announce($userNodes);
        }
    }

    /**
     * Raise EntitiesWritten once per realm and author for the nodes their written origin-user writes touched.
     *
     * @param array<int, array<int, array<string, true>>> $userNodes touched node ids keyed by realm and author
     */
    private function announce(array $userNodes): void
    {
        foreach ($userNodes as $realmId => $byAuthor) {
            foreach ($byAuthor as $authorId => $nodeIds) {
                EntitiesWritten::dispatch($realmId, $authorId, array_keys($nodeIds));
            }
        }
    }

    /**
     * Store the name embedding, the model that made it and the text it was made from on entity nodes of the realm; ids of other realms, of notes or of nodes no longer in the graph are skipped.
     *
     * @param list<array{id: string, text: string, embedding: list<float>}> $embeddings
     */
    public function setNameEmbeddings(int $realmId, int $modelId, array $embeddings): void
    {
        if ($embeddings === []) {
            return;
        }

        $this->connection->client()->run(
            'UNWIND $embeddings AS embedding MATCH (n {id: embedding.id, realm_id: $realmId}) WHERE NOT n:Note '
            .'SET n.name_embedding = embedding.embedding, n.name_embedding_text = embedding.text, n.name_embedding_model_id = $modelId',
            ['embeddings' => $embeddings, 'realmId' => $realmId, 'modelId' => $modelId],
        );
    }

    /**
     * The redirects of the realm, read once per writeAll() call; a redirect recorded during the call is not seen, since merges record theirs before they write.
     */
    private function redirectsOf(int $realmId): RealmRedirects
    {
        return $this->redirectsByRealm[$realmId] ??= $this->redirects->of($realmId);
    }

    /**
     * Resolve the ids of merged nodes to their survivors, validate the write and run its statements in the open transaction; edge and mention ids keep following from the ids the source named.
     * A write whose skip-when-missing nodes are not all in its realm's graph is skipped; a written origin-user write adds the nodes it touched (survivors) to the announced nodes.
     *
     * @param array<int, array<int, array<string, true>>> $userNodes touched node ids keyed by realm and author, to announce after the commit
     * @return bool whether the write was written rather than skipped
     */
    private function writeIn(TransactionInterface $tx, GraphWrite $write, array &$userNodes): bool
    {
        if ($this->missesRequiredNode($tx, $write)) {
            return false;
        }

        $redirects = $this->redirectsOf($write->realmId)->resolve(array_values(array_filter([...$write->touchedIds(), $write->provenance->enrichedNodeId])));
        $resolved = $this->redirected($write, $redirects);

        $existing = $this->existingNodes($tx, $resolved);
        $labels = $this->labelsById($resolved, $existing);
        $edges = $this->validatedEdges($write, $resolved, $labels);
        $this->assertNoPeopleFromEnrichment($resolved, $labels);
        $this->assertEnrichmentOnlyCreates($resolved);
        $this->assertNewNodesConnected($resolved, $existing);
        $this->assertMentionsAllowed($resolved, $labels);
        $this->assertNoteVisibility($resolved, $existing);

        $this->mergeNodes($tx, $resolved);
        $this->createEdges($tx, $resolved, $edges);

        if ($write->provenance->isNoteSourced()) {
            $this->mentionInNote($tx, $write, $redirects);
        }

        if ($write->provenance->origin === 'user') {
            foreach ($resolved->touchedIds() as $id) {
                $userNodes[$write->realmId][$write->provenance->authorId][$id] = true;
            }
        }

        return true;
    }

    /**
     * Tell whether a skip-when-missing node of the write (or its survivor) is not in the write's realm.
     */
    private function missesRequiredNode(TransactionInterface $tx, GraphWrite $write): bool
    {
        if ($write->skipWhenMissing === []) {
            return false;
        }

        $redirects = $this->redirectsOf($write->realmId)->resolve($write->skipWhenMissing);
        $ids = array_values(array_unique(array_map(fn (string $id) => $redirects[$id] ?? $id, $write->skipWhenMissing)));
        $found = $tx->run('MATCH (n {realm_id: $realmId}) WHERE n.id IN $ids AND NOT n:Note RETURN count(DISTINCT n.id) AS found', ['realmId' => $write->realmId, 'ids' => $ids])->first()->get('found');

        return $found < count($ids);
    }

    /**
     * The write with every merged node id replaced by its survivor, the enriched node of an enrichment included; a node written under a merged id only fills the properties its survivor lacks.
     *
     * @param array<string, string> $redirects survivors keyed by merged id
     */
    private function redirected(GraphWrite $write, array $redirects): GraphWrite
    {
        if ($redirects === []) {
            return $write;
        }

        $enrichedNodeId = $write->provenance->enrichedNodeId;

        return new GraphWrite(
            realmId: $write->realmId,
            provenance: $enrichedNodeId !== null && isset($redirects[$enrichedNodeId]) ? $write->provenance->withEnrichedNodeId($redirects[$enrichedNodeId]) : $write->provenance,
            nodes: array_map(
                fn (NodeWrite $node) => isset($redirects[$node->id])
                    ? new NodeWrite($node->label, $redirects[$node->id], $node->properties, $node->createOnly, fillMissing: true)
                    : $node,
                $write->nodes,
            ),
            edges: array_map(
                fn (EdgeWrite $edge) => new EdgeWrite($edge->type, $redirects[$edge->fromId] ?? $edge->fromId, $redirects[$edge->toId] ?? $edge->toId),
                $write->edges,
            ),
            skipWhenMissing: $write->skipWhenMissing,
        );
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
     * Hide one edge of the realm for everyone but the given user and admins in the open transaction, or show it again: set or remove `hidden_for` and `hidden_by_amendment` and nothing else.
     *
     * @throws GraphWriteRefused when the edge is unknown (outside a replay), of another realm or a SAME_AS
     */
    private function hideIn(TransactionInterface $tx, EdgeHiding $hiding): void
    {
        $rows = $tx->run('MATCH ()-[r]->() WHERE r.id = $id RETURN r.realm_id AS realm_id, type(r) AS type LIMIT 1', ['id' => $hiding->edgeId]);

        if ($rows->isEmpty()) {
            if ($hiding->replay) {
                return;
            }

            throw new GraphWriteRefused("Edge {$hiding->edgeId} is not in the graph.");
        }

        $edge = $rows->first();

        if ($edge->get('realm_id') !== $hiding->realmId) {
            throw new GraphWriteRefused("Edge {$hiding->edgeId} belongs to another realm than realm {$hiding->realmId}.");
        }

        if ($edge->get('type') === 'SAME_AS') {
            throw new GraphWriteRefused('A SAME_AS edge cannot be hidden.');
        }

        $set = $hiding->hiddenFor === null
            ? 'REMOVE r.hidden_for, r.hidden_by_amendment'
            : 'SET r.hidden_for = $hiddenFor, r.hidden_by_amendment = $amendmentId';

        $tx->run(
            "MATCH ()-[r]->() WHERE r.id = \$id AND r.realm_id = \$realmId {$set}",
            ['id' => $hiding->edgeId, 'realmId' => $hiding->realmId, 'hiddenFor' => $hiding->hiddenFor, 'amendmentId' => $hiding->amendmentId],
        );
    }

    /**
     * Merge a reviewed SAME_AS edge from a node of the link's first realm to a node of the same label in its second realm, on its deterministic id with the link as source and `linked_realm_id`; the only edge that crosses realms.
     *
     * @throws GraphWriteRefused when the link does not join the realms in this order or is not active (outside a replay), or an end is missing (outside a replay), in the wrong realm, a Note or of another label than the other
     */
    private function sameAsIn(TransactionInterface $tx, SameAsLink $link): void
    {
        if (! $this->realmLinks->joins($link->realmLinkId, $link->realmId, $link->linkedRealmId, activeOnly: ! $link->replay)) {
            throw new GraphWriteRefused("Realm link {$link->realmLinkId} is not an active link from realm {$link->realmId} to realm {$link->linkedRealmId}.");
        }

        $fromId = $this->redirectsOf($link->realmId)->resolve([$link->fromId])[$link->fromId] ?? $link->fromId;
        $toId = $this->redirectsOf($link->linkedRealmId)->resolve([$link->toId])[$link->toId] ?? $link->toId;
        $nodes = [];

        foreach ($tx->run('MATCH (n) WHERE n.id IN $ids RETURN n.id AS id, n.realm_id AS realm_id, labels(n) AS labels', ['ids' => [$fromId, $toId]]) as $row) {
            $nodes[$row->get('id')] = ['realm_id' => $row->get('realm_id'), 'labels' => $row->get('labels')->toArray()];
        }

        if (! isset($nodes[$fromId], $nodes[$toId])) {
            if ($link->replay) {
                return;
            }

            throw new GraphWriteRefused("A node of SAME_AS {$link->fromId} -> {$link->toId} is not in the graph.");
        }

        if ($nodes[$fromId]['realm_id'] !== $link->realmId || $nodes[$toId]['realm_id'] !== $link->linkedRealmId) {
            throw new GraphWriteRefused("SAME_AS {$link->fromId} -> {$link->toId} must run from realm {$link->realmId} to realm {$link->linkedRealmId}.");
        }

        $label = $nodes[$fromId]['labels'][0];

        if ($nodes[$toId]['labels'] !== $nodes[$fromId]['labels'] || $label === self::NOTE_LABEL) {
            throw new GraphWriteRefused("SAME_AS {$link->fromId} -> {$link->toId} must join two entity nodes of one label.");
        }

        $this->ontology->assertRelationship(self::SAME_AS, $label, $label);
        $provenance = $link->provenance();

        $tx->run(
            'MATCH (a {id: $from, realm_id: $realmId}), (b {id: $to, realm_id: $linkedRealmId}) '
            .'MERGE (a)-[r:SAME_AS {id: $id}]->(b) '
            .'ON CREATE SET r = $provenance, r.id = $id, r.realm_id = $realmId, r.linked_realm_id = $linkedRealmId, r.same_as_amendment = $amendmentId, r.valid_from = datetime($provenance.valid_from)',
            [
                'from' => $fromId,
                'to' => $toId,
                'realmId' => $link->realmId,
                'linkedRealmId' => $link->linkedRealmId,
                'id' => EdgeWrite::idOf($link->realmId, $provenance->sourceKind(), $provenance->sourceId(), self::SAME_AS, $link->fromId, $link->toId),
                'provenance' => $provenance->edgeProperties(),
                'amendmentId' => $link->amendmentId,
            ],
        );
    }

    /**
     * Close every open SAME_AS edge of the realm link in the open transaction: set `valid_to` and `closed_by_amendment` and nothing else.
     */
    private function closeSameAsIn(TransactionInterface $tx, SameAsClosure $closure): void
    {
        $tx->run(
            'MATCH ()-[r:SAME_AS {realm_link_id: $linkId, realm_id: $realmId}]->() WHERE r.valid_to IS NULL SET r.valid_to = datetime($validTo), r.closed_by_amendment = $amendmentId',
            [
                'linkId' => $closure->realmLinkId,
                'realmId' => $closure->realmId,
                'validTo' => $closure->validTo->format(DateTimeInterface::RFC3339_EXTENDED),
                'amendmentId' => $closure->amendmentId,
            ],
        );
    }

    /**
     * Add the names a node of the realm (or its survivor) does not carry yet, as name or alias in normalised form, to its aliases in the open transaction, keeping their spelling and order.
     *
     * @throws GraphWriteRefused when the node is unknown (outside a replay) or of another realm
     */
    private function aliasIn(TransactionInterface $tx, AliasAddition $addition): void
    {
        $nodeId = $this->redirectsOf($addition->realmId)->resolve([$addition->nodeId])[$addition->nodeId] ?? $addition->nodeId;
        $rows = $tx->run(
            'MATCH (n {id: $id}) RETURN n.realm_id AS realm_id, labels(n)[0] AS label, coalesce(n.name, n.title) AS name, coalesce(n.aliases, []) AS aliases LIMIT 1',
            ['id' => $nodeId],
        );

        if ($rows->isEmpty()) {
            if ($addition->replay) {
                return;
            }

            throw new GraphWriteRefused("Node {$addition->nodeId} is not in the graph.");
        }

        $node = $rows->first();

        if ($node->get('realm_id') !== $addition->realmId) {
            throw new GraphWriteRefused("Node {$addition->nodeId} belongs to another realm than realm {$addition->realmId}.");
        }

        $aliases = $node->get('aliases')->toArray();
        $known = array_flip(array_map($this->normaliser->normalise(...), [(string) $node->get('name'), ...$aliases]));

        foreach ($addition->names as $name) {
            $normalised = $this->normaliser->normalise($name);

            if ($normalised !== '' && ! isset($known[$normalised])) {
                $aliases[] = trim($name);
                $known[$normalised] = true;
            }
        }

        $this->ontology->assertProperties($node->get('label'), ['aliases' => $aliases]);

        $tx->run('MATCH (n {id: $id, realm_id: $realmId}) SET n.aliases = $aliases', ['id' => $nodeId, 'realmId' => $addition->realmId, 'aliases' => $aliases]);
    }

    /**
     * Fold the removed node into the survivor in the open transaction: fill the survivor's missing properties, clear the survivor's `created_by_enrichment` when the removed node is user-backed (not created by enrichment), move every edge (a closed edge between the two becomes a closed self-loop, a mention of a note the survivor is already mentioned in is dropped), point the enrichment edges about the removed node at the survivor and delete the removed node.
     *
     * @throws GraphWriteRefused when a node is missing, of another realm or of another label than the other, or the two share an open edge that would point at its own node
     */
    private function foldIn(TransactionInterface $tx, NodeMergeChange $merge): void
    {
        $nodes = [];

        foreach ($tx->run('MATCH (n) WHERE n.id IN $ids RETURN n.id AS id, n.realm_id AS realm_id, labels(n) AS labels, properties(n) AS properties', ['ids' => [$merge->survivorId, $merge->removedId]]) as $row) {
            $nodes[$row->get('id')] = ['realm_id' => $row->get('realm_id'), 'labels' => $row->get('labels')->toArray(), 'properties' => $row->get('properties')->toArray()];
        }

        foreach ([$merge->survivorId, $merge->removedId] as $id) {
            if (($nodes[$id]['realm_id'] ?? null) !== $merge->realmId) {
                throw new GraphWriteRefused("Node {$id} is not a node of realm {$merge->realmId}.");
            }
        }

        if ($nodes[$merge->survivorId]['labels'] !== $nodes[$merge->removedId]['labels']) {
            throw new GraphWriteRefused("Node {$merge->removedId} has another label than node {$merge->survivorId}.");
        }

        $parameters = ['survivor' => $merge->survivorId, 'removed' => $merge->removedId, 'realmId' => $merge->realmId];

        if ($tx->run('MATCH ({id: $survivor, realm_id: $realmId})-[r]-({id: $removed, realm_id: $realmId}) WHERE r.valid_to IS NULL RETURN count(r) AS shared', $parameters)->first()->get('shared') > 0) {
            throw new GraphWriteRefused("Node {$merge->removedId} shares an open edge with node {$merge->survivorId}; close or reject it before merging.");
        }

        $fill = array_diff_key($nodes[$merge->removedId]['properties'], $nodes[$merge->survivorId]['properties'], array_flip(['id', 'realm_id', 'created_by_batch', 'created_by_enrichment']));

        if ($fill !== []) {
            $tx->run('MATCH (a {id: $survivor, realm_id: $realmId}) SET a += $fill', [...$parameters, 'fill' => array_map(fn (mixed $value) => $value instanceof CypherList ? $value->toArray() : $value, $fill)]);
        }

        if (! isset($nodes[$merge->removedId]['properties']['created_by_enrichment'])) {
            $tx->run('MATCH (a {id: $survivor, realm_id: $realmId}) REMOVE a.created_by_enrichment', $parameters);
        }

        $tx->run(
            <<<'CYPHER'
                MATCH (b {id: $removed, realm_id: $realmId})-[m:MENTIONED_IN]->(note)
                MATCH (a {id: $survivor, realm_id: $realmId})
                OPTIONAL MATCH (a)-[kept:MENTIONED_IN {source_note_id: m.source_note_id}]->(note)
                WITH a, m, note, count(kept) AS kept
                FOREACH (_ IN CASE WHEN kept = 0 THEN [1] ELSE [] END | CREATE (a)-[moved:MENTIONED_IN]->(note) SET moved = properties(m))
                DELETE m
                CYPHER,
            $parameters,
        );

        $types = $tx->run('MATCH ({id: $removed, realm_id: $realmId})-[r]-() RETURN DISTINCT type(r) AS type', $parameters);

        foreach ($types as $row) {
            $type = $this->identifier($row->get('type'));
            $tx->run("MATCH (b {id: \$removed, realm_id: \$realmId})-[old:{$type}]->(o) MATCH (a {id: \$survivor, realm_id: \$realmId}) CREATE (a)-[moved:{$type}]->(o) SET moved = properties(old) DELETE old", $parameters);
            $tx->run("MATCH (o)-[old:{$type}]->(b {id: \$removed, realm_id: \$realmId}) MATCH (a {id: \$survivor, realm_id: \$realmId}) CREATE (o)-[moved:{$type}]->(a) SET moved = properties(old) DELETE old", $parameters);
        }

        $tx->run('MATCH ()-[r {enriched_node_id: $removed, realm_id: $realmId}]->() SET r.enriched_node_id = $survivor', $parameters);
        $tx->run('MATCH (b {id: $removed, realm_id: $realmId}) DETACH DELETE b', $parameters);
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
     * Validate every edge between its resolved endpoints and return it with its canonical type and the id that follows from the endpoints its source named.
     *
     * @param GraphWrite $write the write as its source made it
     * @param GraphWrite $resolved the same write with merged node ids replaced by their survivors
     * @param array<string, string> $labels
     * @return list<array{id: string, type: string, from: string, to: string}>
     */
    private function validatedEdges(GraphWrite $write, GraphWrite $resolved, array $labels): array
    {
        return array_map(function (EdgeWrite $named, EdgeWrite $edge) use ($write, $labels): array {
            foreach ([$edge->fromId, $edge->toId] as $id) {
                if (! isset($labels[$id])) {
                    throw new GraphWriteRefused("Edge {$edge->type} refers to node {$id}, which is neither in the write nor in the graph.");
                }
            }

            $type = $this->ontology->assertRelationship($edge->type, $labels[$edge->fromId], $labels[$edge->toId]);

            if ($type === self::SAME_AS) {
                throw new GraphWriteRefused('A SAME_AS edge comes only from a reviewed proposal of an active realm link.');
            }

            return [
                'id' => $named->id($write->realmId, $write->provenance, $type),
                'type' => $type,
                'from' => $edge->fromId,
                'to' => $edge->toId,
            ];
        }, $write->edges, $resolved->edges);
    }

    /**
     * For an enrichment write, refuse a Person node or an edge touching a Person, since nothing about people comes from outside.
     *
     * @param array<string, string> $labels
     */
    private function assertNoPeopleFromEnrichment(GraphWrite $write, array $labels): void
    {
        if (! $write->provenance->isEnrichment()) {
            return;
        }

        foreach ($write->touchedIds() as $id) {
            if ($labels[$id] === self::PERSON_LABEL) {
                throw new GraphWriteRefused("Enrichment {$write->provenance->enrichmentId} touches Person {$id}; nothing about people comes from enrichment.");
            }
        }
    }

    /**
     * For an enrichment write, refuse a node that is not create-only, since enrichment never changes a node that is already in the graph.
     *
     * @throws GraphWriteRefused when an enrichment node would set properties on an existing node
     */
    private function assertEnrichmentOnlyCreates(GraphWrite $write): void
    {
        if (! $write->provenance->isEnrichment()) {
            return;
        }

        foreach ($write->nodes as $node) {
            if (! $node->createOnly) {
                throw new GraphWriteRefused("Enrichment {$write->provenance->enrichmentId} writes node {$node->id} without create-only; enrichment never changes an existing node.");
            }
        }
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
     * Merge the write's nodes on id, one statement per label and mode, filling nodes last; nodes an import or enrichment creates remember its batch or enrichment for undo and depth,
     * create-only nodes never change an existing node and filling nodes only add the properties an existing node lacks.
     */
    private function mergeNodes(TransactionInterface $tx, GraphWrite $write): void
    {
        $modes = [
            'set' => ' SET n += node.properties',
            'create' => ', n += node.properties',
            'fill' => ' WITH n, node, properties(n) AS kept SET n += node.properties SET n += kept',
        ];
        $groups = [];

        foreach ($write->nodes as $node) {
            $mode = $node->createOnly ? 'create' : ($node->fillMissing ? 'fill' : 'set');
            $groups[$mode][$node->label][] = ['id' => $node->id, 'properties' => $node->properties];
        }

        foreach ($modes as $mode => $set) {
            foreach ($groups[$mode] ?? [] as $label => $nodes) {
                $tx->run(
                    sprintf(
                        'UNWIND $nodes AS node MERGE (n:%s {id: node.id}) ON CREATE SET n.realm_id = $realmId, n.created_by_batch = $batchId, n.created_by_enrichment = $enrichmentId%s',
                        $this->identifier($label),
                        $set,
                    ),
                    ['nodes' => $nodes, 'realmId' => $write->realmId, 'batchId' => $write->provenance->importBatchId, 'enrichmentId' => $write->provenance->enrichmentId],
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
     * Link every touched node (its survivor, once) to the source note with MENTIONED_IN, once per node and note, creating the note node in the realm when the graph does not hold it yet;
     * each mention gets the deterministic id of the node id the source named first, also one written before edges had ids.
     *
     * @param array<string, string> $redirects survivors keyed by merged id
     */
    private function mentionInNote(TransactionInterface $tx, GraphWrite $write, array $redirects): void
    {
        $provenance = $write->provenance;
        $mentions = [];

        foreach ($write->touchedIds() as $named) {
            $node = $redirects[$named] ?? $named;
            $mentions[$node] ??= ['node' => $node, 'id' => EdgeWrite::idOf($write->realmId, 'note', $provenance->sourceNoteId, self::MENTIONED_IN, $named, $provenance->sourceNoteId)];
        }

        $mentions = array_values($mentions);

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
