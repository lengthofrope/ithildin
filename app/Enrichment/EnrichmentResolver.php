<?php

namespace App\Enrichment;

use App\Imports\EntityMatcher;
use App\Imports\MatchStatus;
use App\Imports\NameNormaliser;
use App\Models\Realm;
use Ramsey\Uuid\Uuid;

/**
 * Resolves the related entities of an enrichment to nodes of the enriched entity's realm only: by external id first, then by a unique name without a conflicting id of the source, else a new node with a deterministic id.
 */
class EnrichmentResolver
{
    private const string NAMESPACE = '3b9e6d14-7c2a-5e8f-a1d0-5f4c8b2e7a93';

    /**
     * @param  EntityMatcher  $matcher  the matcher of entities against the nodes of a realm
     * @param  NameNormaliser  $normaliser  the form names are compared in
     */
    public function __construct(
        private readonly EntityMatcher $matcher,
        private readonly NameNormaliser $normaliser,
    ) {
    }

    /**
     * The deterministic id of a node enrichment creates: the uuid5 of realm, label and `source:id`, or the normalised name when the entity has no id of the source (genres).
     */
    public function newNodeId(int $realmId, EnrichmentSource $source, RelatedEntity $entity): string
    {
        $externalId = $entity->externalIds[$source->value] ?? null;
        $identity = $externalId !== null ? $source->value.':'.$externalId : $this->normaliser->normalise($entity->name);

        return Uuid::uuid5(self::NAMESPACE, $realmId.'|'.$entity->label.'|'.$identity)->toString();
    }

    /**
     * Resolve every entity against the realm's graph as it is now; each entity comes back as stored in the enrichment result, with the node id it resolved to and whether that node is new.
     *
     * @param  list<RelatedEntity>  $related
     * @return list<array{label: string, name: string, kind: string|null, external_ids: array<string, string>, type: string, direction: string, node_id: string, new: bool}>
     */
    public function resolve(Realm $realm, EnrichmentSource $source, array $related): array
    {
        $this->matcher->forget();

        return array_map(function (RelatedEntity $entity) use ($realm, $source): array {
            $nodeId = $this->existingNodeId($realm, $source, $entity);

            return [...$entity->toArray(), 'node_id' => $nodeId ?? $this->newNodeId($realm->id, $source, $entity), 'new' => $nodeId === null];
        }, $related);
    }

    /**
     * The id of the realm's node the entity is: the first node with one of its external ids, else the only node with its name that has no other id of the source; null when there is none.
     */
    private function existingNodeId(Realm $realm, EnrichmentSource $source, RelatedEntity $entity): ?string
    {
        $match = $this->matcher->matchInRealm($realm, $entity->label, $entity->name, $entity->externalIds);
        $byExternalId = $entity->externalIds !== [] && $match->candidates !== [] && $this->sharesExternalId($match->candidates[0]['external_ids'], $entity);

        return match (true) {
            $byExternalId => $match->candidates[0]['id'],
            $match->status === MatchStatus::Matched => $match->id(),
            default => null,
        };
    }

    /**
     * Whether a candidate's stored external ids include one of the entity's.
     *
     * @param  list<string>  $stored  external ids as `source:value`
     */
    private function sharesExternalId(array $stored, RelatedEntity $entity): bool
    {
        return array_intersect($stored, $this->matcher->externalKeys($entity->externalIds)) !== [];
    }
}
