<?php

namespace App\ModelProviders\Exceptions;

use App\ModelProviders\ModelRole;
use RuntimeException;

/**
 * No usable model or driver is configured for what the application asked for.
 */
class ModelNotConfigured extends RuntimeException
{
    /**
     * No realm override and no usable default serve the role.
     */
    public static function forRole(ModelRole $role): self
    {
        return new self("No enabled model is configured for the {$role->value} role.");
    }

    /**
     * The target of a realm's embedding switch sits on a disabled provider.
     */
    public static function disabledSwitchTarget(string $model): self
    {
        return new self("The embedding switch target \"{$model}\" is on a disabled provider.");
    }

    /**
     * A provider names a driver the application does not ship.
     */
    public static function unknownDriver(string $driver): self
    {
        return new self("No model driver named \"{$driver}\" is registered.");
    }
}
