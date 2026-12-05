<?php

namespace App\Enrichment;

use App\Enrichment\Exceptions\ExternalIdUnknown;
use App\Enrichment\Exceptions\SourceFailure;
use App\Models\Realm;

/**
 * Maps an external database's answer for one external id to related entities; it only maps, the ontology filter and entity resolution come later.
 */
interface EnrichmentSourceClient
{
    /**
     * Whether the source can enrich an entity of this label and kind.
     */
    public function supports(string $label, ?string $kind = null): bool;

    /**
     * Look the external id up and map the answer.
     *
     * @throws ExternalIdUnknown when the id has a form the source does not know
     * @throws SourceFailure when the source is inactive, rate limited or gave no usable answer
     */
    public function lookup(Realm $realm, string $label, string $externalId, ?string $kind = null): SourceResult;
}
