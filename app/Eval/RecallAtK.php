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
}
