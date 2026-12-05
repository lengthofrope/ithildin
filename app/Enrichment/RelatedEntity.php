<?php

namespace App\Enrichment;

/**
 * An entity a source names around the enriched one, with the relationship it has to it; the ontology filter decides later whether it may be written.
 */
final readonly class RelatedEntity
{
    public const string FROM_RELATED = 'in';

    public const string TO_RELATED = 'out';

    /**
     * @param  string  $label  the ontology label, such as Artist, Organization or Genre
     * @param  string  $name  the name as the source gives it
     * @param  string|null  $kind  the kind property, such as label, director or actor
     * @param  array<string, string>  $externalIds  external ids keyed by source
     * @param  string  $relationshipType  the relationship type, such as MADE or a source role in upper case
     * @param  string  $direction  `in` when the edge runs from the related entity to the enriched one, `out` the other way round
     */
    public function __construct(
        public string $label,
        public string $name,
        public ?string $kind,
        public array $externalIds,
        public string $relationshipType,
        public string $direction,
    ) {
    }

    /**
     * The entity as a plain array, as stored in the enrichment result.
     *
     * @return array{label: string, name: string, kind: string|null, external_ids: array<string, string>, type: string, direction: string}
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'name' => $this->name,
            'kind' => $this->kind,
            'external_ids' => $this->externalIds,
            'type' => $this->relationshipType,
            'direction' => $this->direction,
        ];
    }
}
