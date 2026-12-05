<?php

namespace App\ModelProviders;

use RuntimeException;

/**
 * Thrown when a change to a provider or model would break something that depends on it, such as deleting one in use or disabling a role default.
 */
class ProviderChangeRefused extends RuntimeException
{
    /**
     * The refusal for the action with the reasons that block it.
     *
     * @param  list<string>  $reasons
     */
    public static function because(string $action, array $reasons): self
    {
        return new self($action.' '.implode(' ', $reasons));
    }
}
