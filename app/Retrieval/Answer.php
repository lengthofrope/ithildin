<?php

namespace App\Retrieval;

/**
 * The reply to a question asked in a realm: the answer text, the notes it cites and the notes that were retrieved for it.
 */
final readonly class Answer
{
    /**
     * @param string $text The answer of the query model.
     * @param list<string> $citedNoteIds The cited notes, each one of the retrieved notes.
     * @param list<NoteHit> $hits The notes retrieved and sent to the query model, best first.
     */
    public function __construct(
        public string $text,
        public array $citedNoteIds,
        public array $hits,
    ) {
    }
}
