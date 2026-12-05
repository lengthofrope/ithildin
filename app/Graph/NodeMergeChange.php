<?php

namespace App\Graph;

/**
 * Folding one node of a realm into another of the same label: the removed node's edges move onto the survivor with their ids and provenance, the survivor gains the properties it lacks and the removed node is deleted.
 */
final readonly class NodeMergeChange
{
    /**
     * @param int $realmId the realm both nodes must belong to
     * @param string $survivorId the node that stays
     * @param string $removedId the node that is folded into it and deleted
     */
    public function __construct(
        public int $realmId,
        public string $survivorId,
        public string $removedId,
    ) {
    }
}
