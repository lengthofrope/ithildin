<?php

namespace App\Retrieval;

use RuntimeException;
use Throwable;

/**
 * A question could not be answered: the query model replied without a usable answer, or a model call failed. Never replaced by an uncited answer.
 */
class CouldNotAnswer extends RuntimeException
{
    /**
     * @param string $message What went wrong.
     * @param list<NoteHit> $hits The notes sent to the query model before it failed to answer; empty when the failure came before the query model was called.
     * @param Throwable|null $previous The cause, when a model call failed.
     */
    private function __construct(string $message, public readonly array $hits = [], ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    /**
     * The query model replied, but not with JSON holding a non-blank "answer" string and a "cited_note_ids" list of strings.
     *
     * @param list<NoteHit> $hits The notes the query model was sent.
     */
    public static function malformedReply(string $reply, array $hits): self
    {
        return new self('The query model did not reply with a usable answer. '.mb_substr($reply, 0, 500), $hits);
    }

    /**
     * A model needed for the answer is not configured or could not be called.
     *
     * @param list<NoteHit> $hits The notes the query model was sent when its call failed; empty when the failure came before it.
     */
    public static function callFailed(Throwable $failure, array $hits = []): self
    {
        return new self('A model needed for the answer is unavailable: '.$failure->getMessage(), $hits, $failure);
    }
}
