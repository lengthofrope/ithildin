<?php

namespace App\Discovery;

/**
 * Deterministic label propagation over a weighted, undirected graph: every node starts with its own id as label and, in
 * ascending id order, takes the label with the highest summed edge weight among its neighbours (ties go to the smallest
 * label) until no label changes or the iteration cap is reached. Nodes sharing a label form a group.
 */
class LabelPropagation
{
    /**
     * @param int $maxIterations the most passes over all nodes before the current labels are taken as they are
     *
     * @throws \InvalidArgumentException when the cap is below one
     */
    public function __construct(private readonly int $maxIterations = 20)
    {
        if ($maxIterations < 1) {
            throw new \InvalidArgumentException('Label propagation needs at least one iteration.');
        }
    }

    /**
     * The groups of the graph, each a sorted list of node ids, largest group first and equal sizes by their smallest id.
     * Edges with a weight of zero or less and self loops are ignored, so a node only in such edges is in no group.
     *
     * @param list<array{0: string, 1: string, 2: int|float}> $edges undirected edges as [node, node, weight]; repeated pairs add up
     * @return list<list<string>>
     */
    public function groups(array $edges): array
    {
        $neighbours = $this->neighbours($edges);
        $labels = $this->propagate($neighbours);

        return $this->grouped($labels);
    }

    /**
     * The summed edge weight per neighbour of every node, nodes and neighbours in ascending id order.
     *
     * @param list<array{0: string, 1: string, 2: int|float}> $edges
     * @return array<string, array<string, int|float>>
     */
    private function neighbours(array $edges): array
    {
        $neighbours = [];

        foreach ($edges as [$from, $to, $weight]) {
            $from = (string) $from;
            $to = (string) $to;

            if ($weight <= 0 || $from === $to) {
                continue;
            }

            $neighbours[$from][$to] = ($neighbours[$from][$to] ?? 0) + $weight;
            $neighbours[$to][$from] = ($neighbours[$to][$from] ?? 0) + $weight;
        }

        ksort($neighbours, SORT_STRING);

        foreach ($neighbours as &$weights) {
            ksort($weights, SORT_STRING);
        }

        unset($weights);

        return $neighbours;
    }

    /**
     * Run the passes and return the label of every node.
     *
     * @param array<string, array<string, int|float>> $neighbours
     * @return array<string, string>
     */
    private function propagate(array $neighbours): array
    {
        $labels = [];

        foreach (array_keys($neighbours) as $node) {
            $labels[$node] = (string) $node;
        }

        for ($iteration = 0; $iteration < $this->maxIterations; $iteration++) {
            $changed = false;

            foreach ($neighbours as $node => $weights) {
                $label = $this->strongestLabel($weights, $labels);

                if ($label !== $labels[$node]) {
                    $labels[$node] = $label;
                    $changed = true;
                }
            }

            if (! $changed) {
                break;
            }
        }

        return $labels;
    }

    /**
     * The neighbour label with the highest summed weight, the smallest label on a tie.
     *
     * @param array<string, int|float> $weights
     * @param array<string, string> $labels
     */
    private function strongestLabel(array $weights, array $labels): string
    {
        $totals = [];

        foreach ($weights as $neighbour => $weight) {
            $label = $labels[$neighbour];
            $totals[$label] = ($totals[$label] ?? 0) + $weight;
        }

        $best = null;

        foreach ($totals as $label => $total) {
            $label = (string) $label;

            if ($best === null || $total > $totals[$best] || ($total == $totals[$best] && strcmp($label, $best) < 0)) {
                $best = $label;
            }
        }

        return $best;
    }

    /**
     * The nodes grouped by label, each group sorted, largest first and equal sizes by their smallest id.
     *
     * @param array<string, string> $labels
     * @return list<list<string>>
     */
    private function grouped(array $labels): array
    {
        $groups = [];

        foreach ($labels as $node => $label) {
            $groups[$label][] = (string) $node;
        }

        $groups = array_values($groups);

        foreach ($groups as &$members) {
            sort($members, SORT_STRING);
        }

        unset($members);

        usort($groups, fn (array $a, array $b) => count($b) <=> count($a) ?: strcmp($a[0], $b[0]));

        return $groups;
    }
}
