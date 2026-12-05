<?php

namespace App\Enrichment;

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\NodeWrite;
use App\Graph\Ontology;
use App\Graph\Provenance;
use App\Models\Enrichment;
use App\Notes\NoteVisibility;

/**
 * Turns a stored enrichment into its graph write, the same write every time, live and in a rebuild.
 */
class EnrichmentWrites
{
    private const int SYSTEM_AUTHOR = 0;

    /**
     * @param  Ontology  $ontology  the only reader of the ontology config
     */
    public function __construct(private readonly Ontology $ontology)
    {
    }

    /**
     * The write of the stored result: a create-only node with the source's own data for every related node, one edge per related entity, skipped when the enriched node is gone, with enrichment provenance valid from when it was first written.
     */
    public function forEnrichment(Enrichment $enrichment): GraphWrite
    {
        $nodes = [];
        $edges = [];

        foreach ($enrichment->result ?? [] as $entity) {
            $nodes[$entity['node_id']] ??= new NodeWrite($entity['label'], $entity['node_id'], $this->properties($entity), createOnly: true);
            $edges[] = $entity['direction'] === RelatedEntity::FROM_RELATED
                ? new EdgeWrite($entity['type'], $entity['node_id'], $enrichment->node_id)
                : new EdgeWrite($entity['type'], $enrichment->node_id, $entity['node_id']);
        }

        return new GraphWrite(
            realmId: $enrichment->realm_id,
            provenance: new Provenance(
                authorId: $enrichment->requested_by ?? self::SYSTEM_AUTHOR,
                visibility: NoteVisibility::Shared,
                origin: 'enrichment',
                validFrom: $enrichment->written_at,
                enrichmentId: $enrichment->id,
                enrichmentSource: $enrichment->source->value,
                externalId: $enrichment->external_id,
                enrichedNodeId: $enrichment->node_id,
            ),
            nodes: array_values($nodes),
            edges: $edges,
            skipWhenMissing: [$enrichment->node_id],
        );
    }

    /**
     * The node properties of a stored entity: its name under the label's naming property, its kind and its external ids as `source:value`, leaving out what it lacks.
     *
     * @param  array{label: string, name: string, kind: string|null, external_ids: array<string, string>}  $entity
     * @return array<string, mixed>
     */
    private function properties(array $entity): array
    {
        $externalIds = [];

        foreach ($entity['external_ids'] as $source => $value) {
            $externalIds[] = $source.':'.$value;
        }

        return array_filter([
            $this->ontology->namingProperty($entity['label']) => $entity['name'],
            'kind' => $entity['kind'],
            'external_ids' => $externalIds,
        ], fn (mixed $value) => $value !== null && $value !== []);
    }
}
