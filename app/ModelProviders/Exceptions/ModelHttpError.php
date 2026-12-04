<?php

namespace App\ModelProviders\Exceptions;

/**
 * A model provider answered with a non-2xx HTTP status.
 */
class ModelHttpError extends ModelCallFailed
{
    /**
     * Create the error for the status and a short excerpt of the response body.
     */
    public function __construct(public readonly int $status, string $body = '')
    {
        parent::__construct(trim("Model provider answered HTTP {$status}. ".mb_substr($body, 0, 500)));
    }
}
