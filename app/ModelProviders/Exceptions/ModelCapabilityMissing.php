<?php

namespace App\ModelProviders\Exceptions;

use App\ModelProviders\ModelCapability;
use App\ModelProviders\ModelRole;
use App\Models\ProviderModel;
use RuntimeException;

/**
 * The model configured for a role lacks the capability the role needs.
 */
class ModelCapabilityMissing extends RuntimeException
{
    /**
     * Create the error naming the role, the model and the missing capability.
     */
    public static function for(ModelRole $role, ProviderModel $model, ModelCapability $capability): self
    {
        return new self("Model \"{$model->name}\" is configured for the {$role->value} role but lacks the {$capability->value} capability.");
    }
}
