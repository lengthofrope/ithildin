<?php

namespace App\Enrichment;

use App\Graph\Ontology;
use App\Graph\UnknownOntologyType;
use Illuminate\Support\Facades\Log;

/**
 * Keeps only the related entities the fixed ontology allows around the enriched entity, with their canonical type; everything else is dropped and logged, and nothing about people passes.
 */
class EnrichmentOntologyFilter
{
    private const string PERSON_LABEL = 'Person';

    /**
     * @param  Ontology  $ontology  the only reader of the ontology config
     */
    public function __construct(private readonly Ontology $ontology)
    {
    }

    /**
     * Filter the client's result for an entity of the enriched label; the dropped list keeps the client's reasons and adds one per dropped entity.
     */
    public function filter(EnrichmentSource $source, string $externalId, string $enrichedLabel, SourceResult $result): SourceResult
    {
        $kept = [];
        $dropped = $result->dropped;

        foreach ($result->related as $entity) {
            $reason = $this->reasonToDrop($enrichedLabel, $entity);

            if ($reason === null) {
                $kept[] = $this->canonical($entity);

                continue;
            }

            Log::info('Enrichment dropped a related entity.', ['source' => $source->value, 'external_id' => $externalId, 'reason' => $reason]);
            $dropped[] = $reason;
        }

        return new SourceResult($kept, $dropped);
    }

    /**
     * Why the entity may not be written around an entity of the enriched label, or null when it may.
     */
    private function reasonToDrop(string $enrichedLabel, RelatedEntity $entity): ?string
    {
        if (in_array(self::PERSON_LABEL, [$enrichedLabel, $entity->label], true)) {
            return "{$entity->label} {$entity->name}: nothing about a Person comes from enrichment";
        }

        [$from, $to] = $entity->direction === RelatedEntity::FROM_RELATED ? [$entity->label, $enrichedLabel] : [$enrichedLabel, $entity->label];

        try {
            $this->ontology->assertLabel($entity->label);
            $this->ontology->assertRelationship($entity->relationshipType, $from, $to);
        } catch (UnknownOntologyType $e) {
            return "{$entity->label} {$entity->name} ({$entity->relationshipType} from {$from} to {$to}): {$e->getMessage()}";
        }

        return null;
    }

    /**
     * The entity with its relationship type as the canonical type.
     */
    private function canonical(RelatedEntity $entity): RelatedEntity
    {
        return new RelatedEntity(
            $entity->label,
            $entity->name,
            $entity->kind,
            $entity->externalIds,
            $this->ontology->canonicalRelationship($entity->relationshipType),
            $entity->direction,
        );
    }
}
