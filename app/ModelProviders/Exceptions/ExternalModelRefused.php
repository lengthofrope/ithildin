<?php

namespace App\ModelProviders\Exceptions;

use App\ModelProviders\ModelRole;
use App\Models\ProviderModel;
use App\Models\Realm;

/**
 * A realm that only allows local models resolved to a model whose provider is not local; no client is handed out, so no data leaves the machine.
 */
class ExternalModelRefused extends ModelNotConfigured
{
    /**
     * Create the error naming the realm, the role, the model and where its provider keeps the data.
     */
    public static function for(Realm $realm, ModelRole $role, ProviderModel $model): self
    {
        return new self("Realm \"{$realm->name}\" only allows local models, but the {$role->value} role resolves to \"{$model->name}\" ({$model->provider->data_location->value}).");
    }
}
