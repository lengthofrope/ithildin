<?php

namespace App\ModelProviders\Exceptions;

use App\ModelProviders\ModelCapability;
use App\ModelProviders\ModelRole;
use App\Models\ProviderModel;
use App\Models\Realm;
use RuntimeException;

/**
 * A model setting was not changed: the chosen model cannot serve the role, its provider is disabled or the realm only allows local models.
 */
class ModelSettingRefused extends RuntimeException
{
    /**
     * The model lacks the capability the role needs.
     */
    public static function missingCapability(ModelRole $role, ProviderModel $model, ModelCapability $capability): self
    {
        return new self("Model \"{$model->name}\" cannot serve the {$role->value} role: it has no {$capability->value}.");
    }

    /**
     * The model's provider is disabled.
     */
    public static function disabledProvider(ProviderModel $model): self
    {
        return new self("Model \"{$model->name}\" belongs to the disabled provider \"{$model->provider->name}\".");
    }

    /**
     * The realm only allows local models and the model's provider is not local.
     */
    public static function external(Realm $realm, ProviderModel $model): self
    {
        return new self("Realm \"{$realm->name}\" only allows local models, but \"{$model->name}\" sends data to {$model->provider->data_location->value}.");
    }

    /**
     * The realm cannot become local-only while these roles use an external model.
     *
     * @param  list<ModelRole>  $roles
     */
    public static function externalRoles(Realm $realm, array $roles): self
    {
        $names = implode(', ', array_map(fn (ModelRole $role) => $role->value, $roles));

        return new self("Realm \"{$realm->name}\" cannot allow only local models while these roles use an external model: {$names}.");
    }
}
