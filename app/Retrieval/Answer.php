<?php

namespace App\Retrieval;

/**
 * The reply to a question asked in a realm: the answer text, the notes it cites and the notes that were retrieved for it.
 */
final readonly class Answer
{
    public const NO_MATCHING_NOTES = 'No matching notes found.';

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

    /**
     * The reply when no visible note scores above the similarity threshold, given without asking the query model.
     */
    public static function noMatchingNotes(): self
    {
        return new self(self::NO_MATCHING_NOTES, [], []);
    }

    /**
     * Whether any note was retrieved, so the text comes from the query model rather than meaning "no matching notes".
     */
    public function foundNotes(): bool
    {
        return $this->hits !== [];
    }
}
