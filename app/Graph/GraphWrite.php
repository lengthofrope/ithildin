<?php

namespace App\Graph;

/**
 * Everything one source contributes to the graph of one realm: nodes, edges and their shared provenance.
 */
final readonly class GraphWrite
{
    /**
     * @param int $realmId the realm every node and edge belongs to
     * @param Provenance $provenance where the write comes from and who may see it
     * @param list<NodeWrite> $nodes nodes to merge
     * @param list<EdgeWrite> $edges edges to create
     */
    public function __construct(
        public int $realmId,
        public Provenance $provenance,
        public array $nodes = [],
        public array $edges = [],
    ) {
    }
}
