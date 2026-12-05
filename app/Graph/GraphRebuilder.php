<?php

namespace App\Graph;

use App\Enrichment\EnrichmentStatus;
use App\Enrichment\EnrichmentWrites;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportRowStatus;
use App\Imports\ImportRowWrites;
use App\Models\Enrichment;
use App\Models\GraphAmendment;
use App\Models\ImportRow;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\RealmLink;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;

/**
 * Rebuilds the ontology part of a realm's graph from its sources: stored facts of notes that were not withdrawn and approved, not undone structured import rows, the stored results of done enrichments and the recorded graph amendments (also the SAME_AS and unlink amendments of links whose second realm it is, since deleting its nodes drops those edges), replayed by time through the single graph write path, which announces nothing for a replay.
 */
class GraphRebuilder
{
    /**
     * @param GraphWriter $writer the single write path of the graph
     * @param ImportRowWrites $rowWrites turns an import row with its decisions into a graph write
     * @param GraphAmendments $amendments turns a recorded amendment into its graph change
     * @param EnrichmentWrites $enrichmentWrites turns a stored enrichment into its graph write
     */
    public function __construct(
        private readonly GraphWriter $writer,
        private readonly ImportRowWrites $rowWrites,
        private readonly GraphAmendments $amendments,
        private readonly EnrichmentWrites $enrichmentWrites,
    ) {
    }

    /**
     * Build every write first so a broken source stops the rebuild before anything is deleted, then delete the realm's ontology nodes and edges (never Note or NoteChunk nodes) and replay the writes in creation order, in one transaction so a refused write leaves the graph as it was; an import row and an enrichment are timed by when they were written, an enrichment follows the facts and rows of its second and is skipped when its entity is not rebuilt, and an amendment follows the facts, rows and enrichments of its second, skipped when its edge is no longer written.
     *
     * @return array{facts: int, rows: int, enrichments: int, amendments: int}
     */
    public function rebuild(Realm $realm): array
    {
        $timed = [];
        $facts = 0;
        $rows = 0;

        foreach (NoteFact::query()->with('note')->where('realm_id', $realm->id)->whereHas('note', fn ($query) => $query->whereNull('withdrawn_at'))->orderBy('id')->get() as $fact) {
            foreach ($this->factWrites($realm, $fact) as $write) {
                $timed[] = [$fact->created_at->getTimestamp(), 0, $fact->id, $write];
            }

            $facts++;
        }

        $importRows = ImportRow::query()
            ->with('batch')
            ->where('status', ImportRowStatus::Written->value)
            ->whereHas('batch', fn ($query) => $query->where('realm_id', $realm->id)->where('kind', 'structured')->where('status', ImportBatchStatus::Done->value))
            ->orderBy('id')
            ->get();

        foreach ($importRows as $row) {
            $write = $this->rowWrites->forRow($row->batch, $row, $row->updated_at);

            if ($write !== null) {
                $timed[] = [$row->updated_at->getTimestamp(), 1, $row->id, $write];
                $rows++;
            }
        }

        $enrichments = Enrichment::query()
            ->where('realm_id', $realm->id)
            ->where('status', EnrichmentStatus::Done->value)
            ->orderBy('id')
            ->get();

        foreach ($enrichments as $enrichment) {
            $timed[] = [$enrichment->written_at->getTimestamp(), 2, $enrichment->id, $this->enrichmentWrites->forEnrichment($enrichment)];
        }

        $amendments = GraphAmendment::query()
            ->where('realm_id', $realm->id)
            ->orWhere(fn ($query) => $query
                ->whereIn('kind', [GraphAmendmentKind::SameAs->value, GraphAmendmentKind::Unlink->value])
                ->whereIn('payload->realm_link_id', RealmLink::query()->where('realm_b_id', $realm->id)->pluck('id')->map(fn (int $id) => (string) $id)->all()))
            ->orderBy('id')
            ->get();

        foreach ($amendments as $amendment) {
            $timed[] = [$amendment->created_at->getTimestamp(), 3, $amendment->id, $this->amendments->change($amendment, replay: true)];
        }

        usort($timed, fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $this->writer->writeAll(array_map(fn (array $item) => $item[3], $timed), fn (TransactionInterface $tx) => $this->deleteOntologyGraph($tx, $realm), replay: true);

        return ['facts' => $facts, 'rows' => $rows, 'enrichments' => $enrichments->count(), 'amendments' => $amendments->count()];
    }

    /**
     * The graph writes of a stored note fact, with the note's author and visibility: its nodes (create-only for a linked node) at the note's time, and every edge that carries its own confidence and start of validity, as an extraction fact does, in a write of its own; edges without them (manual facts) go with the nodes at confidence 1.0.
     *
     * @return list<GraphWrite>
     */
    private function factWrites(Realm $realm, NoteFact $fact): array
    {
        $note = $fact->note;
        $provenance = fn (float $confidence, DateTimeInterface $validFrom) => new Provenance(
            authorId: $note->author_id,
            visibility: $note->visibility,
            sourceNoteId: $note->id,
            confidence: $confidence,
            validFrom: $validFrom,
        );
        $plain = array_values(array_filter($fact->payload['edges'], fn (array $edge) => ! isset($edge['confidence'])));
        $writes = [];

        if ($fact->payload['nodes'] !== [] || $plain !== []) {
            $writes[] = new GraphWrite(
                realmId: $realm->id,
                provenance: $provenance(1.0, $note->created_at),
                nodes: array_map(fn (array $node) => new NodeWrite($node['label'], $node['id'], $node['properties'], $node['create_only'] ?? false), $fact->payload['nodes']),
                edges: array_map(fn (array $edge) => new EdgeWrite($edge['type'], $edge['from'], $edge['to']), $plain),
            );
        }

        foreach ($fact->payload['edges'] as $edge) {
            if (isset($edge['confidence'])) {
                $writes[] = new GraphWrite(
                    realmId: $realm->id,
                    provenance: $provenance((float) $edge['confidence'], CarbonImmutable::parse($edge['valid_from'])),
                    edges: [new EdgeWrite($edge['type'], $edge['from'], $edge['to'])],
                );
            }
        }

        return $writes;
    }

    /**
     * Delete every node of the realm that is not a Note or NoteChunk, with its edges.
     */
    private function deleteOntologyGraph(TransactionInterface $tx, Realm $realm): void
    {
        $tx->run(
            'MATCH (n {realm_id: $realmId}) WHERE NOT n:Note AND NOT n:NoteChunk DETACH DELETE n',
            ['realmId' => $realm->id],
        );
    }
}
