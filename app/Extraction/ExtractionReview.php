<?php

namespace App\Extraction;

use App\Graph\ContradictionFinder;
use App\Graph\EdgeWrite;
use App\Graph\GraphAmendments;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\Neo4jConnection;
use App\Graph\NodeWrite;
use App\Graph\Ontology;
use App\Graph\Provenance;
use App\Graph\UnknownOntologyType;
use App\Imports\EntityMatcher;
use App\Imports\MatchStatus;
use App\Imports\NameNormaliser;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Permissions\PermissionFilter;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Ramsey\Uuid\Uuid;

/**
 * The human review of an extraction's proposals: every approval goes through the single graph write path with the note as source and is kept as a note fact for rebuilds; a rejection writes nothing.
 * An edge that ends a fact or replaces the open fact of a single type closes the open facts it contradicts through graph amendments, in the same graph transaction as its own fact.
 * A member's correction holds the closure of the corrected fact and, for a replace, the fact that replaces it between fixed graph nodes; both are approved or rejected as they stand, the closure first.
 */
class ExtractionReview
{
    private const NAMESPACE = '4c0f6f53-6d1e-4f43-9a55-2a8f3c1d7e90';

    private const CLOSED = 'This extraction is no longer open for review.';

    private const NODE_FIELDS = ['label', 'properties'];

    private const EDGE_FIELDS = ['type', 'valid_from'];

    /**
     * @param GraphWriter $writer the single write path of the graph
     * @param Ontology $ontology the only reader of the ontology config
     * @param ExtractableTypes $types the labels and relationship types an extraction may propose
     * @param EntityMatcher $matcher finds existing nodes of a label by normalised name
     * @param GraphAmendments $amendments the only recorder of graph amendments
     * @param PermissionFilter $permissions the single rule for what a user may see
     * @param Neo4jConnection $connection the app's Neo4j client binding
     * @param NameNormaliser $normaliser the form names are compared in
     * @param ContradictionFinder $contradictions finds the open facts a proposed edge closes
     */
    public function __construct(
        private readonly GraphWriter $writer,
        private readonly Ontology $ontology,
        private readonly ExtractableTypes $types,
        private readonly EntityMatcher $matcher,
        private readonly GraphAmendments $amendments,
        private readonly PermissionFilter $permissions,
        private readonly Neo4jConnection $connection,
        private readonly NameNormaliser $normaliser,
        private readonly ContradictionFinder $contradictions,
    ) {
    }

    /**
     * Approve a proposed item as it stands (its edit when it has one) and write it to the graph.
     *
     * @throws AuthorizationException when the user may not decide on the extraction
     * @throws ReviewDecisionRefused when the item no longer fits the ontology, is no longer proposed, is a node with options or an edge endpoint is not approved yet
     */
    public function approve(User $user, ExtractionItem $item): void
    {
        $this->authorize($user, $item->extraction);
        $this->assertNotAmbiguous($item);

        $this->approveAs($user, $item, $item->edited ?? $item->proposal);
    }

    /**
     * Edit a proposed item (label and properties of a node, relation type and valid_from of an edge), keep the edit next to the untouched proposal and approve the edited version.
     *
     * @param array<string, mixed> $changes the fields to change
     *
     * @throws AuthorizationException when the user may not decide on the extraction
     * @throws ReviewDecisionRefused when the edit leaves the ontology, the item is no longer proposed, is a node with options, an edge endpoint is not approved yet or the item belongs to a correction
     */
    public function edit(User $user, ExtractionItem $item, array $changes): void
    {
        $this->authorize($user, $item->extraction);
        $this->assertNotAmbiguous($item);

        if ($this->isCorrection($item->extraction)) {
            throw new ReviewDecisionRefused('A correction cannot be edited; approve or reject it.');
        }

        $fields = $item->kind === 'node' ? self::NODE_FIELDS : self::EDGE_FIELDS;
        $unknown = array_diff(array_keys($changes), $fields);

        if ($unknown !== []) {
            throw new ReviewDecisionRefused('A '.$item->kind.' edit cannot change '.implode(', ', $unknown).'.');
        }

        $current = $item->edited ?? $item->proposal;
        $edited = [...$current, ...$changes];

        if ($item->kind === 'node') {
            $edited['properties'] = $this->carryNamingProperty($current, $edited);
        }

        $this->approveAs($user, $item, $edited, true);
    }

    /**
     * The properties of an edited node; when its label changed to one with another naming property, the old naming value moves to the new key unless that key was submitted non-empty.
     *
     * @param array<string, mixed> $current the node before the edit
     * @param array<string, mixed> $edited the node with the submitted changes
     * @return mixed the properties to validate
     */
    private function carryNamingProperty(array $current, array $edited): mixed
    {
        $properties = $edited['properties'] ?? null;

        if (! is_array($properties) || ! is_string($edited['label'] ?? null) || $edited['label'] === $current['label'] || ! $this->types->allowsLabel($edited['label'])) {
            return $properties;
        }

        $old = $this->ontology->namingProperty($current['label']);
        $new = $this->ontology->namingProperty($edited['label']);

        if ($old === $new) {
            return $properties;
        }

        $moved = $properties[$old] ?? null;
        unset($properties[$old]);

        if (is_string($moved) && trim($moved) !== '' && (! is_string($properties[$new] ?? null) || trim($properties[$new]) === '')) {
            $properties[$new] = $moved;
        }

        return $properties;
    }

    /**
     * Link a proposed node to an existing node of its label that the reviewer sees in the realm, by default its suggested match: the node counts as approved under the existing id, its edges point there and no node is created;
     * the write is create-only (ADR-014), so a rebuild recreates the node from the link when no other source does, and a proposed name the node does not carry yet becomes its alias through an amendment.
     *
     * @param string|null $nodeId the node to link to; null takes the suggested match
     *
     * @throws AuthorizationException when the user may not decide on the extraction
     * @throws ReviewDecisionRefused when the item is not a node, has no node to link to, the node is not a visible node of the item's label in the realm or the item is no longer proposed
     */
    public function link(User $user, ExtractionItem $item, ?string $nodeId = null): void
    {
        $this->authorize($user, $item->extraction);

        $nodeId ??= $item->suggested_match['id'] ?? null;

        if ($item->kind !== 'node' || $nodeId === null) {
            throw new ReviewDecisionRefused("Item {$item->key} has no existing node to link to.");
        }

        $proposal = $item->edited ?? $item->proposal;
        $existing = $this->linkableNode($user, $item, $nodeId);

        if ($existing['label'] !== $proposal['label']) {
            throw new ReviewDecisionRefused("Item {$item->key} is a {$proposal['label']} and cannot be linked to a {$existing['label']}.");
        }

        $naming = $this->ontology->namingProperty($existing['label']);
        $node = ['label' => $existing['label'], 'id' => $nodeId, 'properties' => [$naming => $existing['name']], 'create_only' => true];
        $proposed = $proposal['properties'][$naming] ?? null;
        $known = array_map($this->normaliser->normalise(...), [$existing['name'], ...$existing['aliases']]);
        $alias = is_string($proposed) && trim($proposed) !== '' && ! in_array($this->normaliser->normalise($proposed), $known, true)
            ? fn (GraphWrite $fact) => $this->amendments->alias($user, $item->extraction->realm, $nodeId, [$proposed], [$fact])
            : null;

        $this->decide($user, $item, ExtractionItemStatus::Approved, ['linked_node_id' => $nodeId], ['nodes' => [$node], 'edges' => []], $alias);
    }

    /**
     * The label, name and aliases of a node of the item's realm that the user sees.
     *
     * @return array{label: string, name: string, aliases: list<string>}
     *
     * @throws ReviewDecisionRefused when the realm holds no such node visible to the user
     */
    private function linkableNode(User $user, ExtractionItem $item, string $nodeId): array
    {
        $visible = $this->permissions->visibleNode($user, $item->extraction->realm, 'n');
        $rows = $this->connection->client()->run(
            "MATCH (n {id: \$id}) WHERE {$visible->where} RETURN labels(n)[0] AS label, coalesce(n.name, n.title) AS name, coalesce(n.aliases, []) AS aliases LIMIT 1",
            [...$visible->parameters, 'id' => $nodeId],
        );

        if ($rows->isEmpty()) {
            throw new ReviewDecisionRefused("Node {$nodeId} is not a node you can see in this realm.");
        }

        $row = $rows->first();

        return ['label' => $row->get('label'), 'name' => (string) $row->get('name'), 'aliases' => $row->get('aliases')->toArray()];
    }

    /**
     * Reject a proposed item; nothing reaches the graph.
     *
     * @throws AuthorizationException when the user may not decide on the extraction
     * @throws ReviewDecisionRefused when the item is no longer proposed
     */
    public function reject(User $user, ExtractionItem $item): void
    {
        $this->authorize($user, $item->extraction);

        $this->decide($user, $item, ExtractionItemStatus::Rejected);
    }

    /**
     * Approve every proposed item of the extraction, closures before nodes before edges; items waiting for a new type, nodes with options and the edges of those nodes stay as they are.
     *
     * @return int the number of approved items
     *
     * @throws AuthorizationException when the user may not decide on the extraction
     * @throws ReviewDecisionRefused when another decision on an item came first
     */
    public function approveAll(User $user, Extraction $extraction): int
    {
        $this->authorize($user, $extraction);

        $approved = 0;
        $skipped = [];

        foreach ([ExtractionItemKind::Closure->value, ExtractionItemKind::Node->value, ExtractionItemKind::Edge->value] as $kind) {
            $items = $extraction->items()->where('kind', $kind)->where('status', ExtractionItemStatus::Proposed->value)->orderBy('id')->get();

            foreach ($items as $item) {
                $version = $item->edited ?? $item->proposal;

                if (($item->kind === 'node' && $item->options) || ($item->kind === 'edge' && (isset($skipped[$version['from']]) || isset($skipped[$version['to']])))) {
                    $skipped[$item->key] = true;

                    continue;
                }

                $this->approveAs($user, $item, $version);
                $approved++;
            }
        }

        return $approved;
    }

    /**
     * Refuse a plain decision on a node whose ambiguous phrase offers options: the reviewer links it or rejects it.
     *
     * @throws ReviewDecisionRefused when the item is a node with options
     */
    private function assertNotAmbiguous(ExtractionItem $item): void
    {
        if ($item->kind === 'node' && $item->options) {
            throw new ReviewDecisionRefused("Item {$item->key} is ambiguous; link it to one of its options or reject it.");
        }
    }

    /**
     * Reject the still open edges that start or end at the rejected node.
     */
    private function rejectEdgesOf(User $user, ExtractionItem $node): void
    {
        $node->extraction->items()
            ->where('kind', 'edge')
            ->whereIn('status', [ExtractionItemStatus::Proposed->value, ExtractionItemStatus::WaitingType->value])
            ->where(fn ($query) => $query->where('proposal->from', $node->key)->orWhere('proposal->to', $node->key))
            ->update(['status' => ExtractionItemStatus::Rejected->value, 'decided_by' => $user->id, 'decided_at' => now()]);
    }

    /**
     * Reject every still open edge of the extraction, such as the fact that would replace a corrected fact whose closure was rejected.
     */
    private function rejectOpenEdges(User $user, Extraction $extraction): void
    {
        $extraction->items()
            ->where('kind', ExtractionItemKind::Edge->value)
            ->whereIn('status', [ExtractionItemStatus::Proposed->value, ExtractionItemStatus::WaitingType->value])
            ->update(['status' => ExtractionItemStatus::Rejected->value, 'decided_by' => $user->id, 'decided_at' => now()]);
    }

    /**
     * Mark the extraction reviewed when none of its items is proposed or waiting for a type.
     */
    private function closeIfDone(Extraction $extraction): void
    {
        $open = $extraction->items()->whereIn('status', [ExtractionItemStatus::Proposed->value, ExtractionItemStatus::WaitingType->value])->exists();

        if (! $open) {
            Extraction::query()->whereKey($extraction->id)->where('status', ExtractionStatus::Proposed->value)->update(['status' => ExtractionStatus::Reviewed->value]);
        }
    }

    /**
     * Check the given version against the ontology as it stands now (a released node of a new label or an edge whose endpoint was edited may no longer fit), approve the item with it and write it.
     *
     * @param array<string, mixed> $proposal the version to write
     * @param bool $keepEdit whether to keep the checked version as the item's edit
     *
     * @throws ReviewDecisionRefused when the version leaves the ontology
     */
    private function approveAs(User $user, ExtractionItem $item, array $proposal, bool $keepEdit = false): void
    {
        if ($item->kind === ExtractionItemKind::Closure->value) {
            $this->approveClosure($user, $item);

            return;
        }

        if ($this->isCorrection($item->extraction)) {
            $this->approveCorrectionEdge($user, $item, $proposal);

            return;
        }

        $attributes = [];
        $write = null;

        if ($item->kind === 'node') {
            $proposal = $this->validNode($proposal);
            $payload = $this->nodePayload($item, $proposal);
            $attributes['duplicate_of_existing'] = $this->duplicatesExisting($user, $item->realm, $proposal);
        } else {
            $proposal = $this->validEdge($item->extraction, $proposal);
            $payload = $this->edgePayload($item, $proposal);
            $closes = $this->closesOf($item->extraction, $proposal) ?? [];
            $attributes['closes'] = json_encode($closes, JSON_THROW_ON_ERROR);
            $write = $this->temporalWrite($user, $item->extraction, $proposal, $payload['edges'][0], $closes);
            $payload = ($proposal['ended'] ?? false) ? null : $payload;
        }

        if ($keepEdit) {
            $attributes['edited'] = json_encode($proposal, JSON_THROW_ON_ERROR);
        }

        $this->decide($user, $item, ExtractionItemStatus::Approved, $attributes, $payload, $write);
    }

    /**
     * Whether the extraction holds a member's correction of a fact about themselves rather than proposals from the extractor.
     */
    private function isCorrection(Extraction $extraction): bool
    {
        return $extraction->note->origin === NoteOrigin::Correction;
    }

    /**
     * Approve the closure of a corrected fact: close the edge at the asked moment with the correction note as source, without a note fact.
     *
     * @throws ReviewDecisionRefused when the fact was closed or changed meanwhile
     */
    private function approveClosure(User $user, ExtractionItem $item): void
    {
        $extraction = $item->extraction;
        $edgeId = $item->proposal['edge_id'];
        $validTo = CarbonImmutable::parse($item->proposal['valid_to']);

        $this->decide($user, $item, ExtractionItemStatus::Approved, write: fn () => $this->closeAll($user, $extraction->realm, [$edgeId], $validTo, $extraction->note_id, []));
    }

    /**
     * Approve the fact that replaces a corrected one, once its closure is approved: keep it as a note fact with its existing ends create-only (ADR-014) and a new end under the item's graph id, and write it together with the closings of the other open facts it contradicts, with the correction note as their source.
     *
     * @param array{type: string, valid_from: string, ends: array{from: array{label: string, id: string|null, name: string, new: bool}, to: array{label: string, id: string|null, name: string, new: bool}}} $proposal
     *
     * @throws ReviewDecisionRefused when the closure of the corrected fact is not approved or a fact it closes changed meanwhile
     */
    private function approveCorrectionEdge(User $user, ExtractionItem $item, array $proposal): void
    {
        $closure = $item->extraction->items()->where('kind', ExtractionItemKind::Closure->value)->first();

        if ($closure?->status !== ExtractionItemStatus::Approved) {
            throw new ReviewDecisionRefused('Approve the closure of the corrected fact before the fact that replaces it.');
        }

        $nodes = [];
        $ids = [];

        foreach (['from', 'to'] as $side) {
            $end = $proposal['ends'][$side];
            $ids[$side] = $end['new'] ? $this->nodeId($item) : $end['id'];
            $nodes[] = ['label' => $end['label'], 'id' => $ids[$side], 'properties' => [$this->ontology->namingProperty($end['label']) => $end['name']], 'create_only' => ! $end['new']];
        }

        $payload = ['nodes' => $nodes, 'edges' => [[
            'type' => $proposal['type'],
            'from' => $ids['from'],
            'to' => $ids['to'],
            'confidence' => $item->confidence ?? 1.0,
            'valid_from' => $proposal['valid_from'],
        ]]];
        $extraction = $item->extraction;
        $closes = $this->correctionCloses($item, $proposal);
        $write = fn (?GraphWrite $fact) => $this->closeAll($user, $extraction->realm, array_column($closes, 'id'), CarbonImmutable::parse($proposal['valid_from']), $extraction->note_id, [$fact]);

        $this->decide($user, $item, ExtractionItemStatus::Approved, ['closes' => json_encode($closes, JSON_THROW_ON_ERROR)], $payload, $write);
    }

    /**
     * The open facts, visible to the correcting member, that the fact replacing a corrected one closes from its start, such as the new partner's own partner fact for a single type; the corrected fact itself is left out, since its closure is reviewed on its own.
     *
     * @param array{type: string, valid_from: string, ends: array{from: array{id: string|null, new: bool}, to: array{id: string|null, new: bool}}} $proposal
     * @return list<array{id: string, description: string}>
     */
    private function correctionCloses(ExtractionItem $item, array $proposal): array
    {
        $extraction = $item->extraction;
        $corrected = $extraction->items()->where('kind', ExtractionItemKind::Closure->value)->first()?->proposal['edge_id'];
        $ids = array_map(fn (array $end) => $end['new'] ? $this->nodeId($item) : $end['id'], $proposal['ends']);

        try {
            $closes = $this->contradictions->closes($extraction->note->author, $extraction->realm, $proposal['type'], $ids['from'], $ids['to'], false, CarbonImmutable::parse($proposal['valid_from']));
        } catch (UnknownOntologyType) {
            return [];
        }

        return array_values(array_filter($closes, fn (array $closed) => $closed['id'] !== $corrected));
    }

    /**
     * How an approved edge reaches the graph: an ended edge only closes the facts it ends; an edge with an end is written and closed at that end; any other edge is written and closes the facts it replaces at its start; all in one graph transaction with the note as source of the closings.
     *
     * @param array{from: string, type: string, to: string, valid_from: string|null, ended?: bool, valid_to?: string|null} $proposal
     * @param array{type: string, from: string, to: string, valid_from: string} $edge the edge between the graph ids of its ends
     * @param list<array{id: string, description: string}> $closes the open facts the edge closes
     * @return callable(GraphWrite|null): void
     *
     * @throws ReviewDecisionRefused when the end of the edge does not lie after its start
     */
    private function temporalWrite(User $user, Extraction $extraction, array $proposal, array $edge, array $closes): callable
    {
        $realm = $extraction->realm;
        $noteId = $extraction->note_id;
        $closing = fn (array $edgeIds, DateTimeInterface $moment, array $writes) => $this->closeAll($user, $realm, $edgeIds, $moment, $noteId, $writes);

        if ($proposal['ended'] ?? false) {
            $moment = $this->closingMoment($extraction, $proposal);

            return fn (?GraphWrite $fact) => $closing(array_column($closes, 'id'), $moment, []);
        }

        if (($proposal['valid_to'] ?? null) !== null) {
            $end = $this->startOf($proposal['valid_to']);

            if ($end <= CarbonImmutable::parse($edge['valid_from'])) {
                throw new ReviewDecisionRefused('valid_to must lie after the start of the fact (its valid_from, else the date of the note).');
            }

            return fn (?GraphWrite $fact) => $closing([$fact->edges[0]->id($fact->realmId, $fact->provenance, $edge['type'])], $end, [$fact]);
        }

        $moment = $this->closingMoment($extraction, $proposal);

        return fn (?GraphWrite $fact) => $closing(array_column($closes, 'id'), $moment, [$fact]);
    }

    /**
     * Close the edges with the facts written first, all or nothing; a refused closure, such as of a fact closed meanwhile, refuses the decision.
     *
     * @param list<string> $edgeIds
     * @param list<GraphWrite> $writes
     *
     * @throws ReviewDecisionRefused when the graph refuses a closure or write
     */
    private function closeAll(User $user, Realm $realm, array $edgeIds, DateTimeInterface $moment, string $noteId, array $writes): void
    {
        try {
            $this->amendments->closeAll($user, $realm, $edgeIds, $moment, $noteId, $writes);
        } catch (GraphWriteRefused $refused) {
            throw new ReviewDecisionRefused('A fact this edge closes changed meanwhile; reload and review it again. '.$refused->getMessage(), previous: $refused);
        }
    }

    /**
     * When the facts an edge closes stop holding: for an ended edge its valid_to, else the time the note was written, never its valid_from, which is when the ended fact started; for any other edge its valid_from, else the time the note was written.
     *
     * @param array{valid_from: string|null, ended?: bool, valid_to?: string|null} $proposal
     */
    private function closingMoment(Extraction $extraction, array $proposal): DateTimeInterface
    {
        $date = ($proposal['ended'] ?? false) ? ($proposal['valid_to'] ?? null) : $proposal['valid_from'];

        return $date === null ? CarbonImmutable::instance($extraction->note->created_at) : $this->startOf($date);
    }

    /**
     * The open facts, visible to the note's author, that the edge closes once both its ends are approved, null while an end is still open; none for an edge with an end of its own (a past fact), invalid dates or a type outside the ontology.
     * The author's visibility is never wider than the reviewer's, so a reviewing admin cannot close a fact the author does not see.
     *
     * @param array<string, mixed> $proposal the edge as it would be approved
     * @return list<array{id: string, description: string}>|null
     */
    private function closesOf(Extraction $extraction, array $proposal): ?array
    {
        $from = $extraction->items()->where('kind', 'node')->where('key', $proposal['from'] ?? null)->first();
        $to = $extraction->items()->where('kind', 'node')->where('key', $proposal['to'] ?? null)->first();

        if ($from?->status !== ExtractionItemStatus::Approved || $to?->status !== ExtractionItemStatus::Approved) {
            return null;
        }

        $ended = (bool) ($proposal['ended'] ?? false);
        $validTo = $proposal['valid_to'] ?? null;

        if ((! $ended && $validTo !== null) || ! ExtractionSchema::isValidFrom($proposal['valid_from'] ?? null) || ! ExtractionSchema::isValidFrom($validTo)) {
            return [];
        }

        try {
            return $this->contradictions->closes($extraction->note->author, $extraction->realm, (string) $proposal['type'], $this->nodeId($from), $this->nodeId($to), $ended, $this->closingMoment($extraction, $proposal));
        } catch (UnknownOntologyType) {
            return [];
        }
    }

    /**
     * Store on every proposed edge of the extraction the open facts it closes, now that an approval may have fixed its ends or closed one of those facts; for a correction, the facts the replacing fact closes besides the corrected one.
     */
    private function refreshCloses(Extraction $extraction): void
    {
        foreach ($extraction->items()->where('kind', 'edge')->where('status', ExtractionItemStatus::Proposed->value)->get() as $edge) {
            $closes = $this->isCorrection($extraction) ? $this->correctionCloses($edge, $edge->proposal) : $this->closesOf($extraction, $edge->edited ?? $edge->proposal);
            ExtractionItem::query()->whereKey($edge->id)->update(['closes' => $closes === null ? null : json_encode($closes, JSON_THROW_ON_ERROR)]);
        }
    }

    /**
     * Whether a node of the label with the same normalised name or alias that the reviewer may see is already in the realm's graph.
     *
     * @param array{label: string, properties: array<string, mixed>} $node
     */
    private function duplicatesExisting(User $user, Realm $realm, array $node): bool
    {
        $name = $node['properties'][$this->ontology->namingProperty($node['label'])];
        $this->matcher->forget();

        return $this->matcher->match($user, $realm, $node['label'], $name, [])->status !== MatchStatus::New;
    }

    /**
     * The edited node when its label may be proposed by extraction, its properties are allowed and it keeps a name.
     *
     * @param array<string, mixed> $node
     * @return array{label: string, properties: array<string, mixed>}
     *
     * @throws ReviewDecisionRefused
     */
    private function validNode(array $node): array
    {
        $label = $node['label'] ?? null;

        if (! is_string($label) || ! $this->types->allowsLabel($label)) {
            throw new ReviewDecisionRefused('Unknown label '.json_encode($label, JSON_UNESCAPED_UNICODE).'.');
        }

        if (! is_array($node['properties'] ?? null)) {
            throw new ReviewDecisionRefused('Properties must be a list of names and values.');
        }

        try {
            $this->ontology->assertProperties($label, $node['properties']);
        } catch (UnknownOntologyType $unknown) {
            throw new ReviewDecisionRefused($unknown->getMessage(), previous: $unknown);
        }

        $naming = $this->ontology->namingProperty($label);
        $name = $node['properties'][$naming] ?? null;

        if (! is_string($name) || trim($name) === '') {
            throw new ReviewDecisionRefused("A {$label} needs its naming property \"{$naming}\".");
        }

        return ['label' => $label, 'properties' => $node['properties']];
    }

    /**
     * The edited edge with its canonical type, when extraction may propose the type, it fits the labels of its endpoints and its valid_from and valid_to are a year, month or day with the end after the start; `ended` and `valid_to` are kept only when set.
     *
     * @param array<string, mixed> $edge
     * @return array{from: string, type: string, to: string, valid_from: string|null, ended?: true, valid_to?: string}
     *
     * @throws ReviewDecisionRefused
     */
    private function validEdge(Extraction $extraction, array $edge): array
    {
        $validFrom = $edge['valid_from'] ?? null;
        $validTo = $edge['valid_to'] ?? null;

        if (! ExtractionSchema::isValidFrom($validFrom)) {
            throw new ReviewDecisionRefused('valid_from must be a year, month or day like 2019, 2019-06 or 2019-06-03.');
        }

        if (! ExtractionSchema::isValidFrom($validTo)) {
            throw new ReviewDecisionRefused('valid_to must be a year, month or day like 2019, 2019-06 or 2019-06-03.');
        }

        if (! ExtractionSchema::endsAfterStart($validFrom, $validTo)) {
            throw new ReviewDecisionRefused('valid_to must lie after valid_from.');
        }

        try {
            $type = $this->ontology->canonicalRelationship((string) $edge['type']);

            if (! $this->types->allowsRelationship($type)) {
                throw new ReviewDecisionRefused("Relationship type {$type} cannot be proposed by extraction.");
            }

            $this->ontology->assertRelationship($type, $this->endpointLabel($extraction, $edge['from']), $this->endpointLabel($extraction, $edge['to']));
        } catch (UnknownOntologyType $unknown) {
            throw new ReviewDecisionRefused($unknown->getMessage(), previous: $unknown);
        }

        $valid = ['from' => $edge['from'], 'type' => $type, 'to' => $edge['to'], 'valid_from' => $validFrom];

        if ($edge['ended'] ?? false) {
            $valid['ended'] = true;
        }

        if ($validTo !== null) {
            $valid['valid_to'] = $validTo;
        }

        return $valid;
    }

    /**
     * The label a node item of the extraction is written with: its edit, else its proposal.
     */
    private function endpointLabel(Extraction $extraction, string $key): string
    {
        $node = $this->nodeItem($extraction, $key);

        return ($node->edited ?? $node->proposal)['label'];
    }

    /**
     * The node item of the extraction with the key.
     *
     * @throws ReviewDecisionRefused when the extraction holds no such node
     */
    private function nodeItem(Extraction $extraction, string $key): ExtractionItem
    {
        return $extraction->items()->where('kind', 'node')->where('key', $key)->first()
            ?? throw new ReviewDecisionRefused("The extraction proposes no node {$key}.");
    }

    /**
     * The graph id a new node item is written under: stable per item, so a rebuild writes the same id.
     */
    public function nodeId(ExtractionItem $item): string
    {
        return $item->linked_node_id ?? Uuid::uuid5(self::NAMESPACE, 'extraction-item|'.$item->id)->toString();
    }

    /**
     * Throw unless the user may decide on the extraction and it is still open for review.
     *
     * @throws AuthorizationException when the user may not decide on it
     * @throws ReviewDecisionRefused when the extraction is no longer proposed
     */
    private function authorize(User $user, Extraction $extraction): void
    {
        if (Gate::forUser($user)->denies('decide', $extraction)) {
            throw new AuthorizationException('You may not review the proposals of this note.');
        }

        if ($extraction->status !== ExtractionStatus::Proposed) {
            throw new ReviewDecisionRefused(self::CLOSED);
        }
    }

    /**
     * Claim the still proposed item for the decision and, for an approval, keep the fact and write it in the same database transaction, so a refused graph write leaves the item proposed; a rejected node takes its open edges along, a rejected closure every open edge of the correction, an approval refreshes what the open edges close (a node may fix their ends, an edge may close their facts), and the extraction is reviewed once nothing is open.
     *
     * @param array<string, mixed> $attributes further columns to set with the decision
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}|null $payload the fact to keep and write, null for none
     * @param (callable(GraphWrite|null): mixed)|null $write writes the fact (null when there is none) to the graph in place of a plain write, such as together with an alias or with the closings of an edge in one graph transaction
     *
     * @throws ReviewDecisionRefused when another decision came first
     */
    private function decide(User $user, ExtractionItem $item, ExtractionItemStatus $status, array $attributes = [], ?array $payload = null, ?callable $write = null): void
    {
        DB::transaction(function () use ($user, $item, $status, $attributes, $payload, $write): void {
            $open = Extraction::query()->whereKey($item->extraction_id)->where('status', ExtractionStatus::Proposed->value)->lockForUpdate()->exists();

            if (! $open) {
                throw new ReviewDecisionRefused(self::CLOSED);
            }

            $claimed = ExtractionItem::query()
                ->whereKey($item->id)
                ->where('status', ExtractionItemStatus::Proposed->value)
                ->update([...$attributes, 'status' => $status->value, 'decided_by' => $user->id, 'decided_at' => now()]);

            if ($claimed !== 1) {
                throw new ReviewDecisionRefused("Item {$item->key} was already decided.");
            }

            $fact = $payload === null ? null : $this->keepFact($item->extraction, $payload);

            if ($write !== null) {
                $write($fact);
            } elseif ($fact !== null) {
                $this->writer->write($fact);
            }

            if ($status === ExtractionItemStatus::Rejected && $item->kind === 'node') {
                $this->rejectEdgesOf($user, $item);
            }

            if ($status === ExtractionItemStatus::Rejected && $item->kind === ExtractionItemKind::Closure->value) {
                $this->rejectOpenEdges($user, $item->extraction);
            }

            if ($status === ExtractionItemStatus::Approved) {
                $this->refreshCloses($item->extraction);
            }

            $this->closeIfDone($item->extraction);
        });

        $item->refresh();
    }

    /**
     * Keep the fact for rebuilds and return its graph write with the note's author, visibility and time as provenance; an edge carries its own confidence and start of validity.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $payload
     */
    private function keepFact(Extraction $extraction, array $payload): GraphWrite
    {
        $note = $extraction->note;
        NoteFact::create(['note_id' => $note->id, 'realm_id' => $extraction->realm_id, 'payload' => $payload]);

        $edge = $payload['edges'][0] ?? null;

        return new GraphWrite(
            realmId: $extraction->realm_id,
            provenance: new Provenance(
                authorId: $note->author_id,
                visibility: $note->visibility,
                sourceNoteId: $note->id,
                confidence: $edge['confidence'] ?? 1.0,
                validFrom: $edge === null ? $note->created_at : CarbonImmutable::parse($edge['valid_from']),
            ),
            nodes: array_map(fn (array $node) => new NodeWrite($node['label'], $node['id'], $node['properties'], $node['create_only'] ?? false), $payload['nodes']),
            edges: array_map(fn (array $edge) => new EdgeWrite($edge['type'], $edge['from'], $edge['to']), $payload['edges']),
        );
    }

    /**
     * The fact of a node item: the node under its graph id.
     *
     * @param array{label: string, properties: array<string, mixed>} $proposal
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function nodePayload(ExtractionItem $item, array $proposal): array
    {
        return ['nodes' => [['label' => $proposal['label'], 'id' => $this->nodeId($item), 'properties' => $proposal['properties']]], 'edges' => []];
    }

    /**
     * The fact of an edge item between the graph ids of its approved endpoints, with its confidence and start of validity (else the note's time).
     *
     * @param array{from: string, type: string, to: string, valid_from: string|null} $proposal
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     *
     * @throws ReviewDecisionRefused when an endpoint is not approved
     */
    private function edgePayload(ExtractionItem $item, array $proposal): array
    {
        $extraction = $item->extraction;
        $validFrom = $proposal['valid_from'] === null ? $extraction->note->created_at : $this->startOf($proposal['valid_from']);

        return ['nodes' => [], 'edges' => [[
            'type' => $proposal['type'],
            'from' => $this->endpointId($extraction, $proposal['from']),
            'to' => $this->endpointId($extraction, $proposal['to']),
            'confidence' => $item->confidence ?? 1.0,
            'valid_from' => CarbonImmutable::instance($validFrom)->format(DateTimeInterface::RFC3339_EXTENDED),
        ]]];
    }

    /**
     * The graph id of the approved node item with the key.
     *
     * @throws ReviewDecisionRefused when the node is not approved
     */
    private function endpointId(Extraction $extraction, string $key): string
    {
        $node = $this->nodeItem($extraction, $key);

        if ($node->status !== ExtractionItemStatus::Approved) {
            throw new ReviewDecisionRefused("Approve or link node {$key} before its edges.");
        }

        return $this->nodeId($node);
    }

    /**
     * The first moment of a year, month or day written as YYYY, YYYY-MM or YYYY-MM-DD.
     */
    private function startOf(string $date): DateTimeInterface
    {
        return CarbonImmutable::parse(ExtractionSchema::startOf($date), 'UTC')->startOfDay();
    }
}
