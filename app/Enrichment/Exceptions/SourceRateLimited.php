<?php

namespace App\Enrichment\Exceptions;

/**
 * Thrown when the local budget of the source is spent or the source answered 429; retry after the given seconds, or after the backoff when the source named none.
 */
class SourceRateLimited extends SourceFailure
{
    /**
     * Create the exception with the seconds to wait, if known.
     */
    public function __construct(string $message, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}
