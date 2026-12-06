<?php

namespace App\Querying;

/**
 * A part of a realm's graph as the graph view draws it: an optional start node, the nodes and edges, and whether a limit cut it.
 */
final readonly class GraphSlice
{
    /**
     * @param array{id: string, label: string, name: string|null, details: array<string, mixed>}|null $node the start node, null for the overview
     * @param list<array{id: string, label: string, name: string|null, details: array<string, mixed>}> $nodes every node drawn, the start node included
     * @param list<array{id: string, type: string, from: string, to: string, origin: string, valid_from: string|null, valid_to: string|null, source_note_id: mixed}> $edges the edges between the nodes, in their stored direction
     * @param bool $cut whether a limit left nodes out
     */
    public function __construct(
        public ?array $node,
        public array $nodes,
        public array $edges,
        public bool $cut,
    ) {
    }

    /**
     * The slice as the JSON endpoints answer it.
     *
     * @return array{node: array<string, mixed>|null, nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, cut: bool}
     */
    public function toArray(): array
    {
        return ['node' => $this->node, 'nodes' => $this->nodes, 'edges' => $this->edges, 'cut' => $this->cut];
    }
}
