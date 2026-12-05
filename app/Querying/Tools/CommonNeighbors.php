<?php

namespace App\Querying\Tools;

use App\Graph\UnknownOntologyType;
use App\Permissions\Validity;
use App\Querying\AgentTool;
use App\Querying\ToolArguments;
use App\Querying\ToolContext;
use App\Querying\ToolResult;

/**
 * Returns the nodes linked to both of two visible nodes, with the visible edges on each side, optionally of one relationship type on both.
 */
final class CommonNeighbors implements AgentTool
{
    public const LIMIT = 50;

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
        return 'common_neighbors';
    }

    /**
     * {@inheritDoc}
     */
    public function description(): string
    {
        return sprintf('Find what two entities have in common: at most %d entities linked to both, with the facts on each side, optionally of one relationship type such as LIKES.', self::LIMIT);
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
                'type' => ['type' => 'string', 'description' => 'A relationship type both facts must have, such as LIKES; any when left out.'],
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

        try {
            $pattern = $this->traversal->typePattern(isset($arguments['type']) ? [$arguments['type']] : null);
        } catch (UnknownOntologyType $e) {
            return ToolResult::error($e->getMessage().' Use a relationship type between entities.');
        }

        $validity = Validity::now();
        $ends = [];

        foreach ([$arguments['a'], $arguments['b']] as $id) {
            $end = $this->traversal->visibleNode($context, $id, $validity);

            if ($end === null) {
                return $this->traversal->notFound($id);
            }

            $ends[] = $end;
        }

        $edgeA = $this->traversal->edgeCondition($context, 'ra', $validity);
        $edgeB = $this->traversal->edgeCondition($context, 'rb', $validity);
        $node = $this->traversal->nodeCondition($context, 'c', $validity);
        $rows = $this->traversal->run(
            "MATCH (a) WHERE a.id = \$a AND a.realm_id = \$permission_realm_id
            MATCH (b) WHERE b.id = \$b AND b.realm_id = \$permission_realm_id
            MATCH (a)-[ra{$pattern}]-(c)-[rb{$pattern}]-(b)
            WHERE c <> a AND c <> b AND {$edgeA->where} AND {$edgeB->where} AND {$node->where}
            WITH c, collect(DISTINCT {$this->traversal->edgeMap('ra')}) AS edges_a, collect(DISTINCT {$this->traversal->edgeMap('rb')}) AS edges_b
            RETURN {$this->traversal->nodeMap('c')} AS node, edges_a, edges_b ORDER BY node.name, node.id LIMIT \$limit",
            [...$edgeA->parameters, ...$edgeB->parameters, ...$node->parameters, 'a' => $arguments['a'], 'b' => $arguments['b'], 'limit' => self::LIMIT + 1],
        );

        return $this->result($ends, array_slice($rows, 0, self::LIMIT), count($rows) > self::LIMIT);
    }

    /**
     * The neighbours with their edges for the model, and every node and edge as citable items.
     *
     * @param list<array{id: string, label: string, name: string|null, origin: string}> $ends
     * @param list<array{node: array<string, mixed>, edges_a: list<array<string, mixed>>, edges_b: list<array<string, mixed>>}> $rows
     */
    private function result(array $ends, array $rows, bool $cut): ToolResult
    {
        $neighbours = array_map(fn (array $row) => [...$this->traversal->shown($row['node']), 'edges_a' => $row['edges_a'], 'edges_b' => $row['edges_b']], $rows);
        $edges = [];

        foreach ($rows as $row) {
            foreach ([...$row['edges_a'], ...$row['edges_b']] as $edge) {
                $edges[$edge['id']] ??= $edge;
            }
        }

        $note = $cut ? ['note' => sprintf('cut at %d entities; ask with a type', self::LIMIT)] : [];

        return ToolResult::data(
            [...$note, 'a' => $this->traversal->shown($ends[0]), 'b' => $this->traversal->shown($ends[1]), 'neighbours' => $neighbours],
            [...$ends, ...array_column($rows, 'node')],
            array_values($edges),
        );
    }
}
