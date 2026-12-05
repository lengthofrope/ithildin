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
     * @param list<string> $skipWhenMissing node ids that must be in the realm's graph; when one is not, the write is skipped instead of refused
     */
    public function __construct(
        public int $realmId,
        public Provenance $provenance,
        public array $nodes = [],
        public array $edges = [],
        public array $skipWhenMissing = [],
    ) {
    }

    /**
     * The ids of the start and end nodes of the edges.
     *
     * @return list<string>
     */
    public function endpointIds(): array
    {
        return array_values(array_unique(array_merge([], ...array_map(fn (EdgeWrite $edge) => [$edge->fromId, $edge->toId], $this->edges))));
    }

    /**
     * The ids of every node the write touches: its nodes and the endpoints of its edges.
     *
     * @return list<string>
     */
    public function touchedIds(): array
    {
        return array_values(array_unique([...array_map(fn (NodeWrite $node) => $node->id, $this->nodes), ...$this->endpointIds()]));
    }
}
