<?php

namespace App\Eval;

/**
 * Recall@k of the expected fixture notes: per question the share of expected notes among the top k retrieved notes.
 */
class RecallAtK
{
    /**
     * @param  int  $k  how many retrieved notes count, in retrieval order
     */
    public function __construct(private readonly int $k) {}

    /**
     * Return |expected ∩ retrieved top k| / |expected|, or null (n/a) when the question expects no notes.
     *
     * @param  list<string>  $expectedNoteIds
     * @param  list<string>  $retrievedNoteIds  in retrieval order
     */
    public function forQuestion(array $expectedNoteIds, array $retrievedNoteIds): ?float
    {
        if ($expectedNoteIds === []) {
            return null;
        }

        $found = array_intersect($expectedNoteIds, array_slice($retrievedNoteIds, 0, $this->k));

        return count($found) / count($expectedNoteIds);
    }

    /**
     * Average the recall of the questions per type, in order of first appearance; n/a questions are left out, and a type with only n/a questions is null.
     *
     * @param  iterable<array{type: string, recall: ?float}>  $recalls
     * @return array<string, ?float>
     */
    public function averagePerType(iterable $recalls): array
    {
        $byType = [];

        foreach ($recalls as $recall) {
            $byType[$recall['type']] ??= [];

            if ($recall['recall'] !== null) {
                $byType[$recall['type']][] = $recall['recall'];
            }
        }

        return array_map(
            fn (array $values): ?float => $values === [] ? null : array_sum($values) / count($values),
            $byType,
        );
    }
}
