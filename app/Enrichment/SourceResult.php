<?php

namespace App\Enrichment;

/**
 * What a source client found for one entity: the related entities and the items it could not map.
 */
final readonly class SourceResult
{
    /**
     * @param  list<RelatedEntity>  $related
     * @param  list<string>  $dropped  a short reason per item the client could not map
     */
    public function __construct(
        public array $related,
        public array $dropped = [],
    ) {
    }
}
