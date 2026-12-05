<?php

namespace App\ModelProviders\Exceptions;

/**
 * A model provider refused the request's credentials with HTTP 401 or 403, usually because of a wrong or missing API key.
 */
class ModelAuthenticationFailed extends ModelHttpError
{
    /**
     * Whether the status means the provider refused the credentials.
     */
    public static function covers(int $status): bool
    {
        return $status === 401 || $status === 403;
    }
}
