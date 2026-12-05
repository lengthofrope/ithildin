<?php

namespace App\Querying\Tools;

use App\Graph\UnknownOntologyType;
use App\Permissions\Validity;
use App\Querying\AgentTool;
use App\Querying\ToolArguments;
use App\Querying\ToolContext;
use App\Querying\ToolResult;

/**
 * Returns the nodes one or two hops from a visible node and the edges that reach them, every edge and node on the way passing the permission filter.
 */
final class GetNeighbors implements AgentTool
{
    public const MAX_DEPTH = 2;

    public const PATH_LIMIT = 100;

    /**
     * @param GraphTraversal $traversal the shared start node, permission conditions and result shapes
     */
    public function __construct(private readonly GraphTraversal $traversal)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function name(): string
    {
        return 'get_neighbors';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return 'Get the entities linked to an entity and the facts (edges) that link them, at depth 1 or 2, optionally only through the given relationship types.';
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'description' => 'The entity id from find_entity.'],
                'types' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Relationship types to follow, such as LIKES; all when left out.'],
                'depth' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_DEPTH, 'description' => 'How many hops to go, 1 (default) or 2.'],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function run(ToolContext $context, array $arguments): ToolResult
    {
        $invalid = ToolArguments::validate($this->parameters(), $arguments);

        if ($invalid !== null) {
            return $invalid;
        }

        try {
            $pattern = $this->traversal->typePattern($arguments['types'] ?? null);
        } catch (UnknownOntologyType $e) {
            return ToolResult::error($e->getMessage().' Use a relationship type between entities.');
        }

        $validity = Validity::now();
        $start = $this->traversal->visibleNode($context, $arguments['id'], $validity);

        if ($start === null) {
            return $this->traversal->notFound($arguments['id']);
        }

        $depth = (int) ($arguments['depth'] ?? 1);
        $edge = $this->traversal->edgeCondition($context, 'r', $validity);
        $node = $this->traversal->nodeCondition($context, 'x', $validity);
        $paths = $this->traversal->run(
            "MATCH (start) WHERE start.id = \$id AND start.realm_id = \$permission_realm_id
            MATCH p = (start)-[{$pattern}*1..{$depth}]-(n)
            WHERE n <> start AND ALL(r IN relationships(p) WHERE {$edge->where}) AND ALL(x IN nodes(p) WHERE {$node->where})
            WITH p ORDER BY length(p) LIMIT \$limit
            RETURN [x IN nodes(p) | {$this->traversal->nodeMap('x')}] AS nodes, [r IN relationships(p) | {$this->traversal->edgeMap('r')}] AS edges",
            [...$edge->parameters, ...$node->parameters, 'id' => $start['id'], 'limit' => self::PATH_LIMIT + 1],
        );

        return $this->result($start, array_slice($paths, 0, self::PATH_LIMIT), count($paths) > self::PATH_LIMIT);
    }

    /**
     * Collect the neighbours at their smallest depth and each edge once, with its direction seen from the endpoint nearer the start.
     *
     * @param array{id: string, label: string, name: string|null, origin: string} $start
     * @param list<array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}> $paths
     */
    private function result(array $start, array $paths, bool $cut): ToolResult
    {
        $depths = [$start['id'] => 0];
        $nodes = [$start['id'] => $start];

        foreach ($paths as $path) {
            foreach ($path['nodes'] as $hop => $pathNode) {
                $depths[$pathNode['id']] = min($depths[$pathNode['id']] ?? $hop, $hop);
                $nodes[$pathNode['id']] ??= $pathNode;
            }
        }

        $edges = [];

        foreach ($paths as $path) {
            foreach ($path['edges'] as $pathEdge) {
                $edges[$pathEdge['id']] ??= $pathEdge;
            }
        }

        $neighbours = [];

        foreach ($nodes as $id => $neighbour) {
            if ($id !== $start['id']) {
                $neighbours[] = [...$this->traversal->shown($neighbour), 'depth' => $depths[$id]];
            }
        }

        $shownEdges = array_map(fn (array $edge) => [
            'id' => $edge['id'],
            'type' => $edge['type'],
            'from' => $edge['from'],
            'to' => $edge['to'],
            'direction' => $depths[$edge['from']] <= $depths[$edge['to']] ? 'out' : 'in',
            'origin' => $edge['origin'],
            'enrichment_source' => $edge['enrichment_source'] ?? null,
            'external_id' => $edge['external_id'] ?? null,
            'source_note_id' => $edge['source_note_id'],
            'valid_from' => $edge['valid_from'],
            'valid_to' => $edge['valid_to'],
        ], array_values($edges));

        $note = $cut ? ['note' => sprintf('cut at %d paths; ask for fewer types or depth 1', self::PATH_LIMIT)] : [];

        return ToolResult::data(
            [...$note, 'node' => $this->traversal->shown($start), 'neighbours' => $neighbours, 'edges' => $shownEdges],
            array_values($nodes),
            array_values($edges),
        );
    }
}
