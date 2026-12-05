<?php

namespace App\Graph;

use Ramsey\Uuid\Uuid;

/**
 * One edge of a graph write between two node ids; its properties are the write's provenance and its id follows from where it comes from.
 */
final readonly class EdgeWrite
{
    public const ID_NAMESPACE = '6f1d2c4e-8b3a-5f7d-9e21-4c0a7b5d3e18';

    /**
     * @param string $type the relationship type or one of its synonyms
     * @param string $fromId the id of the start node, in the write or already in the graph
     * @param string $toId the id of the end node, in the write or already in the graph
     */
    public function __construct(
        public string $type,
        public string $fromId,
        public string $toId,
    ) {
    }

    /**
     * The deterministic id of the edge: the uuid5 of realm, source kind, source id, canonical type and endpoints, so writing the same source again names the same edge.
     *
     * @param int $realmId the realm of the write
     * @param Provenance $provenance the source of the write
     * @param string $canonicalType the canonical relationship type of the edge
     */
    public function id(int $realmId, Provenance $provenance, string $canonicalType): string
    {
        return self::idOf($realmId, $provenance->sourceKind(), $provenance->sourceId(), $canonicalType, $this->fromId, $this->toId);
    }

    /**
     * The uuid5 of realm, source kind, source id, type and endpoints, for edges the write path adds on its own such as MENTIONED_IN.
     */
    public static function idOf(int $realmId, string $sourceKind, string $sourceId, string $type, string $fromId, string $toId): string
    {
        return Uuid::uuid5(self::ID_NAMESPACE, implode('|', [$realmId, $sourceKind, $sourceId, $type, $fromId, $toId]))->toString();
    }
}
