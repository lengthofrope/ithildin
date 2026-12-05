<?php

namespace App\Retrieval;

/**
 * Merges rankings by reciprocal rank fusion: each id scores the sum of 1 / (k + rank) over the rankings it appears in, rank counted from 1.
 */
final class ReciprocalRankFusion
{
    public const K = 60;

    /**
     * The ids of all rankings, best summed score first, ties by id; an id found by only one ranking is kept.
     *
     * @param list<list<string>> $rankings each a list of ids, best first
     * @param int $k the constant that damps the weight of the top ranks
     * @return list<array{id: string, score: float}>
     */
    public static function merge(array $rankings, int $k = self::K): array
    {
        $scores = [];

        foreach ($rankings as $ranking) {
            foreach (array_values($ranking) as $rank => $id) {
                $key = 'id:'.$id;
                $scores[$key] = ($scores[$key] ?? 0.0) + 1 / ($k + $rank + 1);
            }
        }

        uksort($scores, fn (string $a, string $b): int => [$scores[$b], $a] <=> [$scores[$a], $b]);

        return array_map(fn (string $key): array => ['id' => substr($key, 3), 'score' => $scores[$key]], array_keys($scores));
    }
}
