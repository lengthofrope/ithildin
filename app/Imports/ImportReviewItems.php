<?php

namespace App\Imports;

use App\Graph\Ontology;
use App\Models\ImportBatch;

/**
 * The items of a proposed batch a reviewer has to look at: conflicts with their candidates and the new entities of check-by-hand labels, each with its decision so far.
 */
class ImportReviewItems
{
    private const CHUNK = 500;

    /**
     * @param Ontology $ontology the only reader of the ontology config
     */
    public function __construct(private readonly Ontology $ontology)
    {
    }

    /**
     * Collect the distinct conflicts and checked entities of the batch, in the order their rows first propose them.
     *
     * @return array{conflicts: list<array<string, mixed>>, checks: list<array<string, mixed>>}
     */
    public function forBatch(ImportBatch $batch): array
    {
        $conflicts = [];
        $checks = [];

        $batch->rows()->where('status', ImportRowStatus::Proposed->value)->orderBy('row_number')->chunk(self::CHUNK, function ($rows) use (&$conflicts, &$checks): void {
            foreach ($rows as $row) {
                foreach ($row->proposal['nodes'] ?? [] as $node) {
                    $isConflict = $node['match'] === MatchStatus::Conflict->value;

                    if ((! $isConflict && ! $node['check']) || isset($conflicts[$node['key']]) || isset($checks[$node['key']])) {
                        continue;
                    }

                    $item = [
                        'key' => $node['key'],
                        'label' => $node['label'],
                        'name' => $node['properties'][$this->ontology->namingProperty($node['label'])] ?? $node['key'],
                        'candidates' => array_map(fn (array $candidate): array => $candidate + ['description' => $this->describe($candidate)], $node['candidates']),
                        'decision' => $row->decision[$node['key']] ?? null,
                    ];
                    $item['picked'] = collect($item['candidates'])->firstWhere('id', $item['decision']['candidate'] ?? null)['description'] ?? null;

                    if ($isConflict) {
                        $conflicts[$node['key']] = $item;
                    } else {
                        $checks[$node['key']] = $item;
                    }
                }
            }
        });

        return ['conflicts' => array_values($conflicts), 'checks' => array_values($checks)];
    }

    /**
     * Name a candidate with its aliases and external ids so same-name candidates can be told apart.
     *
     * @param array{name: string, aliases: list<string>, external_ids: list<string>} $candidate
     */
    private function describe(array $candidate): string
    {
        $details = array_merge($candidate['aliases'], $candidate['external_ids']);

        return $details === [] ? $candidate['name'] : $candidate['name'].' ('.implode(', ', $details).')';
    }
}
