<?php

namespace App\Imports;

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\NodeWrite;
use App\Graph\Ontology;
use App\Graph\Provenance;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use DateTimeInterface;

/**
 * Turns a proposed import row with its review decisions into the graph write of that row.
 */
class ImportRowWrites
{
    /**
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * The graph write of the row: a picked graph candidate is linked and written create-only so a rebuild recreates it when its creating batch was undone, a picked in-batch entity is written as that entity,
     * a rejected entity is left out with its edges and the new nodes only those edges connected; null when nothing is left.
     *
     * @param DateTimeInterface|null $validFrom when the row's facts start to hold; now when null, the original write time on a rebuild
     *
     * @throws ImportReviewRefused when a conflict of the row has no decision or its picked candidate is no longer proposed
     */
    public function forRow(ImportBatch $batch, ImportRow $row, ?DateTimeInterface $validFrom = null): ?GraphWrite
    {
        $decisions = $row->decision ?? [];
        $ids = [];
        $nodes = [];

        foreach ($row->proposal['nodes'] as $node) {
            $decision = isset($decisions[$node['key']]) ? ImportDecision::fromArray($decisions[$node['key']]) : null;

            if ($node['match'] === MatchStatus::Conflict->value && $decision === null) {
                throw new ImportReviewRefused("Conflict {$node['key']} of row {$row->row_number} has no decision.");
            }

            if ($decision?->action === ImportDecision::REJECT) {
                continue;
            }

            if ($decision?->action === ImportDecision::PICK) {
                $candidate = collect($node['candidates'])->firstWhere('id', $decision->candidate);

                if ($candidate === null) {
                    throw new ImportReviewRefused("The picked candidate of {$node['key']} in row {$row->row_number} is no longer proposed.");
                }
                $ids[$node['id']] = $candidate['id'];

                $nodes[$candidate['id']] = new NodeWrite(
                    $node['label'],
                    $candidate['id'],
                    $this->candidateProperties($node['label'], $candidate),
                    createOnly: ! ($candidate['in_batch'] ?? false),
                );

                continue;
            }

            $ids[$node['id']] = $node['id'];
            $nodes[$node['id']] = new NodeWrite($node['label'], $node['id'], $node['properties'], createOnly: $node['create_only'] ?? false);
        }

        $edges = [];
        $lost = [];

        foreach ($row->proposal['edges'] as $edge) {
            if (isset($ids[$edge['from']], $ids[$edge['to']])) {
                $edges[] = new EdgeWrite($edge['type'], $ids[$edge['from']], $ids[$edge['to']]);
            } else {
                $lost[] = $ids[$edge['from']] ?? null;
                $lost[] = $ids[$edge['to']] ?? null;
            }
        }

        $kept = array_flip(array_merge([], ...array_map(fn (EdgeWrite $edge) => [$edge->fromId, $edge->toId], $edges)));
        $nodes = array_filter($nodes, fn (NodeWrite $node) => isset($kept[$node->id]) || ! in_array($node->id, $lost, true));

        if ($nodes === [] && $edges === []) {
            return null;
        }

        return new GraphWrite(
            realmId: $batch->realm_id,
            provenance: new Provenance(
                authorId: $batch->uploader_id,
                visibility: $batch->visibility,
                importRowId: $row->id,
                importBatchId: $batch->id,
                validFrom: $validFrom,
            ),
            nodes: array_values($nodes),
            edges: $edges,
        );
    }

    /**
     * The properties of a picked candidate, in-batch entity or graph node: its name, aliases and external ids.
     *
     * @param array{name: string|null, aliases: list<string>, external_ids: list<string>} $candidate
     * @return array<string, mixed>
     */
    private function candidateProperties(string $label, array $candidate): array
    {
        return array_filter([
            $this->ontology->namingProperty($label) => $candidate['name'],
            'aliases' => $candidate['aliases'],
            'external_ids' => $candidate['external_ids'],
        ], fn (mixed $value) => $value !== []);
    }
}
