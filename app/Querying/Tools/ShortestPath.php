<?php

namespace App\Querying\Tools;

use App\Permissions\Validity;
use App\Querying\AgentTool;
use App\Querying\ToolArguments;
use App\Querying\ToolContext;
use App\Querying\ToolResult;

/**
 * Returns one shortest path of at most four hops between two visible nodes, using only edges and nodes the caller may see now.
 */
final class ShortestPath implements AgentTool
{
    public const MAX_HOPS = 4;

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
        return 'shortest_path';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return sprintf('Find how two entities are connected: the nodes and facts of one shortest path of at most %d hops, or nothing when they are not connected.', self::MAX_HOPS);
    }

    /**
     * {@inheritDoc}
     */
    public function parameters(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'string', 'description' => 'The id of the first entity, from find_entity.'],
                'b' => ['type' => 'string', 'description' => 'The id of the second entity, from find_entity.'],
            ],
            'required' => ['a', 'b'],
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

        if ($arguments['a'] === $arguments['b']) {
            return ToolResult::error('The arguments "a" and "b" must be two different entities.');
        }

        $validity = Validity::now();

        foreach ([$arguments['a'], $arguments['b']] as $id) {
            if ($this->traversal->visibleNode($context, $id, $validity) === null) {
                return $this->traversal->notFound($id);
            }
        }

        $edge = $this->traversal->edgeCondition($context, 'r', $validity);
        $node = $this->traversal->nodeCondition($context, 'x', $validity);
        $rows = $this->traversal->run(
            sprintf(
                'MATCH (a) WHERE a.id = $a AND a.realm_id = $permission_realm_id
                MATCH (b) WHERE b.id = $b AND b.realm_id = $permission_realm_id
                MATCH p = shortestPath((a)-[%s*..%d]-(b))
                WHERE ALL(r IN relationships(p) WHERE %s) AND ALL(x IN nodes(p) WHERE %s)
                RETURN [x IN nodes(p) | %s] AS nodes, [r IN relationships(p) | %s] AS edges LIMIT 1',
                $this->traversal->typePattern(null),
                self::MAX_HOPS,
                $edge->where,
                $node->where,
                $this->traversal->nodeMap('x'),
                $this->traversal->edgeMap('r'),
            ),
            [...$edge->parameters, ...$node->parameters, 'a' => $arguments['a'], 'b' => $arguments['b']],
        );

        if ($rows === []) {
            return ToolResult::data(['hops' => null, 'nodes' => [], 'edges' => [], 'note' => sprintf('not connected within %d hops', self::MAX_HOPS)]);
        }

        $path = $rows[0];

        return ToolResult::data(
            ['hops' => count($path['edges']), 'nodes' => array_map($this->traversal->shown(...), $path['nodes']), 'edges' => $path['edges']],
            $path['nodes'],
            $path['edges'],
        );
    }
}
