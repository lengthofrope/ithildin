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
     * The query model replied, but not with JSON holding a non-blank "answer" string and a "cited_note_ids" list of strings.
     */
    public static function malformedReply(string $reply): self
    {
        return new self('The query model did not reply with a usable answer. '.mb_substr($reply, 0, 500));
    }

    /**
     * A model call needed for the answer failed.
     */
    public static function callFailed(Throwable $failure): self
    {
        return new self('A model call failed while answering: '.$failure->getMessage(), previous: $failure);
    }
}
