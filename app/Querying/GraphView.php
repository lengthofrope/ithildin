<?php

namespace App\Querying;

use App\Models\Realm;
use App\Models\User;
use App\Permissions\Validity;
use App\Querying\Tools\GraphTraversal;

/**
 * The graph page's two reads of a realm, exactly as the user may see it: the neighbourhood of one node and the overview of
 * the whole realm, both through the graph tools' traversal, so the same permission filter holds and no note, note mention or
 * cross-realm link is ever drawn.
 */
final class GraphView
{
    /**
     * @param GraphTraversal $traversal the permission conditions, followed types and node and edge maps the graph tools share
     * @param int $neighbourLimit the most neighbours a neighbourhood returns
     * @param int $overviewLimit the most nodes the overview returns
     */
    public function __construct(
        private readonly GraphTraversal $traversal,
        private readonly int $neighbourLimit = 100,
        private readonly int $overviewLimit = 300,
    ) {
    }

    /**
     * The node with its visible one-hop neighbours (by name, then id, at most the neighbour limit) and the visible edges
     * between it and them; null when the node is unknown, in another realm or invisible to the user.
     */
    public function neighbourhood(User $user, Realm $realm, string $id): ?GraphSlice
    {
        $context = new ToolContext($user, $realm);
        $validity = Validity::now();
        $start = $this->traversal->visibleNode($context, $id, $validity);

        if ($start === null) {
            return null;
        }

        $pattern = $this->traversal->typePattern(null);
        $edge = $this->traversal->edgeCondition($context, 'r', $validity);
        $node = $this->traversal->nodeCondition($context, 'n', $validity);
        $parameters = [...$edge->parameters, ...$node->parameters, 'id' => $start['id']];
        $match = "MATCH (start) WHERE start.id = \$id AND start.realm_id = \$permission_realm_id
            MATCH (start)-[r{$pattern}]-(n) WHERE n <> start AND {$edge->where} AND {$node->where}";

        $rows = $this->traversal->run(
            "{$match} WITH DISTINCT n ORDER BY coalesce(n.name, n.title), n.id LIMIT \$limit RETURN {$this->traversal->nodeMap('n')} AS node",
            [...$parameters, 'limit' => $this->neighbourLimit + 1],
        );
        $neighbours = array_slice(array_column($rows, 'node'), 0, $this->neighbourLimit);
        $edges = $this->traversal->run(
            "{$match} AND n.id IN \$ids WITH DISTINCT r RETURN {$this->traversal->edgeMap('r')} AS edge ORDER BY edge.id",
            [...$parameters, 'ids' => array_column($neighbours, 'id')],
        );

        return new GraphSlice(
            $this->node($start),
            array_map($this->node(...), [$start, ...$neighbours]),
            array_map($this->edge(...), array_column($edges, 'edge')),
            count($rows) > $this->neighbourLimit,
        );
    }

    /**
     * Every visible edge of the realm and its end nodes; above the overview limit only the nodes with the most visible
     * edges (ties by id) and the edges between them, marked as cut.
     */
    public function overview(User $user, Realm $realm): GraphSlice
    {
        $context = new ToolContext($user, $realm);
        $validity = Validity::now();
        $pattern = $this->traversal->typePattern(null);
        $edge = $this->traversal->edgeCondition($context, 'r', $validity);
        $from = $this->traversal->nodeCondition($context, 'a', $validity);
        $to = $this->traversal->nodeCondition($context, 'b', $validity);

        $rows = $this->traversal->run(
            "MATCH (a)-[r{$pattern}]->(b) WHERE {$edge->where} AND {$from->where} AND {$to->where}
            RETURN {$this->traversal->edgeMap('r')} AS edge, {$this->traversal->nodeMap('a')} AS from, {$this->traversal->nodeMap('b')} AS to
            ORDER BY edge.id",
            [...$edge->parameters, ...$from->parameters, ...$to->parameters],
        );

        $nodes = [];
        $degrees = [];

        foreach ($rows as $row) {
            foreach (array_unique([$row['from']['id'], $row['to']['id']]) as $nodeId) {
                $degrees[$nodeId] = ($degrees[$nodeId] ?? 0) + 1;
            }

            $nodes[$row['from']['id']] ??= $this->node($row['from']);
            $nodes[$row['to']['id']] ??= $this->node($row['to']);
        }

        $cut = count($nodes) > $this->overviewLimit;
        $kept = $cut ? $this->bestConnected($degrees) : $nodes;
        $edges = array_values(array_filter(
            array_map(fn (array $row) => $this->edge($row['edge']), $rows),
            fn (array $shown) => isset($kept[$shown['from']], $kept[$shown['to']]),
        ));

        return new GraphSlice(null, $this->byName(array_intersect_key($nodes, $kept)), $edges, $cut);
    }

    /**
     * The ids of the overview limit's nodes with the most edges, ties by id, as keys.
     *
     * @param array<string, int> $degrees edge counts by node id
     *
     * @return array<string, int>
     */
    private function bestConnected(array $degrees): array
    {
        $ids = array_map('strval', array_keys($degrees));
        usort($ids, fn (string $a, string $b) => [$degrees[$b], $a] <=> [$degrees[$a], $b]);

        return array_flip(array_slice($ids, 0, $this->overviewLimit));
    }

    /**
     * Nodes ordered by name, then id, as a list.
     *
     * @param array<string, array{id: string, label: string, name: string|null, details: array<string, mixed>}> $nodes
     *
     * @return list<array{id: string, label: string, name: string|null, details: array<string, mixed>}>
     */
    private function byName(array $nodes): array
    {
        $nodes = array_values($nodes);
        usort($nodes, fn (array $a, array $b) => [$a['name'] ?? '', $a['id']] <=> [$b['name'] ?? '', $b['id']]);

        return $nodes;
    }

    /**
     * A traversal node map in the graph view's node shape, with only the describing properties the node has.
     *
     * @param array{id: string, label: string, name: string|null, details?: array<string, mixed>} $node
     *
     * @return array{id: string, label: string, name: string|null, details: array<string, mixed>}
     */
    private function node(array $node): array
    {
        return [
            'id' => $node['id'],
            'label' => $node['label'],
            'name' => $node['name'],
            'details' => array_filter($node['details'] ?? [], fn (mixed $value) => $value !== null),
        ];
    }

    /**
     * A traversal edge map in the graph view's edge shape.
     *
     * @param array<string, mixed> $edge
     *
     * @return array{id: string, type: string, from: string, to: string, origin: string, valid_from: string|null, valid_to: string|null, source_note_id: mixed}
     */
    private function edge(array $edge): array
    {
        return [
            'id' => $edge['id'],
            'type' => $edge['type'],
            'from' => $edge['from'],
            'to' => $edge['to'],
            'origin' => $edge['origin'],
            'valid_from' => $edge['valid_from'],
            'valid_to' => $edge['valid_to'],
            'source_note_id' => $edge['source_note_id'],
        ];
    }
}
