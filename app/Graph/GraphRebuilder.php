<?php

namespace App\Graph;

use App\Imports\ImportBatchStatus;
use App\Imports\ImportRowStatus;
use App\Imports\ImportRowWrites;
use App\Models\ImportRow;
use App\Models\NoteFact;
use App\Models\Realm;
use Laudis\Neo4j\Contracts\TransactionInterface;

/**
 * Rebuilds the ontology part of a realm's graph from its sources: stored facts of notes that were not withdrawn and approved, not undone structured import rows, replayed through the single graph write path.
 */
class GraphRebuilder
{
    /**
     * @param GraphWriter $writer the single write path of the graph
     * @param ImportRowWrites $rowWrites turns an import row with its decisions into a graph write
     */
    public function __construct(
        private readonly GraphWriter $writer,
        private readonly ImportRowWrites $rowWrites,
    ) {
    }

    /**
     * Build every write first so a broken source stops the rebuild before anything is deleted, then delete the realm's ontology nodes and edges (never Note or NoteChunk nodes) and replay the writes in creation order, in one transaction so a refused write leaves the graph as it was; an import row is timed by when it was written.
     *
     * @return array{facts: int, rows: int}
     */
    public function rebuild(Realm $realm): array
    {
        $timed = [];
        $facts = 0;
        $rows = 0;

        foreach (NoteFact::query()->with('note')->where('realm_id', $realm->id)->whereHas('note', fn ($query) => $query->whereNull('withdrawn_at'))->orderBy('id')->get() as $fact) {
            $timed[] = [$fact->created_at->getTimestamp(), 0, $fact->id, $this->factWrite($realm, $fact)];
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

        usort($timed, fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        $this->writer->writeAll(array_map(fn (array $item) => $item[3], $timed), fn (TransactionInterface $tx) => $this->deleteOntologyGraph($tx, $realm));

        return ['facts' => $facts, 'rows' => $rows];
    }

    /**
     * The graph write of a stored note fact, with the note's author, visibility and creation time.
     */
    private function factWrite(Realm $realm, NoteFact $fact): GraphWrite
    {
        $note = $fact->note;

        return new GraphWrite(
            realmId: $realm->id,
            provenance: new Provenance(authorId: $note->author_id, visibility: $note->visibility, sourceNoteId: $note->id, validFrom: $note->created_at),
            nodes: array_map(fn (array $node) => new NodeWrite($node['label'], $node['id'], $node['properties']), $fact->payload['nodes']),
            edges: array_map(fn (array $edge) => new EdgeWrite($edge['type'], $edge['from'], $edge['to']), $fact->payload['edges']),
        );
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
