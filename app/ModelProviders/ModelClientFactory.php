<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use InvalidArgumentException;

/**
 * The single entry point for model calls: resolves a role and realm to a model and hands out a client for it.
 */
class ModelClientFactory
{
    /**
     * Create the factory on top of the driver registry and the call log.
     */
    public function __construct(private readonly DriverRegistry $drivers, private readonly ModelCallLog $log)
    {
    }

    /**
     * The embeddings client for the realm.
     *
     * @throws ModelNotConfigured
     * @throws ModelCapabilityMissing
     */
    public function embeddings(Realm $realm): EmbeddingsClient
    {
        $model = $this->resolve(ModelRole::Embeddings, $realm);

        return new ModelEmbeddingsClient($this->drivers->driver($model->provider->driver), $model, $realm, $this->log);
    }

    /**
     * The chat client for the role in the realm.
     *
     * @throws ModelNotConfigured
     * @throws ModelCapabilityMissing
     */
    public function chat(ModelRole $role, Realm $realm): ChatClient
    {
        if ($role === ModelRole::Embeddings) {
            throw new InvalidArgumentException('The embeddings role has no chat client; ask for embeddings() instead.');
        }

        $model = $this->resolve($role, $realm);

        return new ModelChatClient($this->drivers->driver($model->provider->driver), $model, $role, $realm, $this->log);
    }

    /**
     * The realm's override when its provider is enabled, else the enabled role default, checked for the role's capability.
     *
     * @throws ModelNotConfigured
     * @throws ModelCapabilityMissing
     */
    private function resolve(ModelRole $role, Realm $realm): ProviderModel
    {
        $model = $this->enabled(RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', $role)->first()?->providerModel)
            ?? $this->enabled(ModelRoleDefault::query()->where('role', $role)->first()?->providerModel)
            ?? throw ModelNotConfigured::forRole($role);

        if (! $model->hasCapability($role->requiredCapability())) {
            throw ModelCapabilityMissing::for($role, $model, $role->requiredCapability());
        }

        return $model;
    }

    /**
     * The model when its provider is enabled, otherwise null.
     */
    private function enabled(?ProviderModel $model): ?ProviderModel
    {
        return $model?->provider->enabled ? $model : null;
    }
}
