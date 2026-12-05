<?php

namespace App\Graph;

/**
 * One edge of a graph write between two node ids; its properties are the write's provenance.
 */
final readonly class EdgeWrite
{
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
}
