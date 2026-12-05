<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ExternalModelRefused;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\Models\EmbeddingSwitch;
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
        return $this->embeddingsClient($this->resolve(ModelRole::Embeddings, $realm), $realm);
    }

    /**
     * The embeddings client for the target of the realm's open embedding switch, null without one; new notes are embedded with it too, while search keeps the model embeddings() hands out until the switch is done (ADR-024).
     *
     * @throws ModelNotConfigured when the target's provider is disabled
     * @throws ExternalModelRefused when the realm only allows local models and the target is not local
     * @throws ModelCapabilityMissing
     */
    public function pendingEmbeddings(Realm $realm): ?EmbeddingsClient
    {
        $model = EmbeddingSwitch::query()->where('realm_id', $realm->id)->open()->latest('id')->first()?->toModel;

        if ($model === null) {
            return null;
        }

        if ($this->enabled($model) === null) {
            throw ModelNotConfigured::disabledSwitchTarget($model->name);
        }

        if ($this->localOnly($realm) && ! $this->isLocal($model)) {
            throw ExternalModelRefused::for($realm, ModelRole::Embeddings, $model);
        }

        if (! $model->hasCapability(ModelCapability::Embeddings)) {
            throw ModelCapabilityMissing::for(ModelRole::Embeddings, $model, ModelCapability::Embeddings);
        }

        return $this->embeddingsClient($model, $realm);
    }

    /**
     * The chat client for the role in the realm. A query model without tool calling is handed out too, so the caller can fall back to a fixed pipeline; the settings refuse to select one.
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
        $driver = $this->drivers->driver($model->provider->driver);

        if (! $driver instanceof ChatDriver) {
            throw $this->driverLacks($model, 'chat');
        }

        return new ModelChatClient($driver, $model, $role, $realm, $this->log);
    }

    /**
     * The model that serves the role: the realm's override when its provider is enabled, else the enabled role default; without a realm, the default. For a local-only realm an external override is skipped and an external default refused. Capabilities are not checked here.
     *
     * @throws ModelNotConfigured
     * @throws ExternalModelRefused
     */
    public function model(ModelRole $role, ?Realm $realm): ProviderModel
    {
        $localOnly = $realm !== null && $this->localOnly($realm);
        $override = $realm === null
            ? null
            : $this->enabled(RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', $role)->first()?->providerModel);

        if ($localOnly && $override !== null && ! $this->isLocal($override)) {
            $override = null;
        }

        $model = $override
            ?? $this->enabled(ModelRoleDefault::query()->where('role', $role)->first()?->providerModel)
            ?? throw ModelNotConfigured::forRole($role);

        if ($localOnly && ! $this->isLocal($model)) {
            throw ExternalModelRefused::for($realm, $role, $model);
        }

        return $model;
    }

    /**
     * The model for the role in the realm, checked for the role's capability except tool calling for the query role, which the client reports through supportsTools().
     *
     * @throws ModelNotConfigured
     * @throws ExternalModelRefused
     * @throws ModelCapabilityMissing
     */
    private function resolve(ModelRole $role, Realm $realm): ProviderModel
    {
        $model = $this->model($role, $realm);

        if ($role !== ModelRole::Query && ! $model->hasCapability($role->requiredCapability())) {
            throw ModelCapabilityMissing::for($role, $model, $role->requiredCapability());
        }

        return $model;
    }

    /**
     * The embeddings client for the model in the realm.
     *
     * @throws ModelCapabilityMissing when the model's driver cannot embed
     */
    private function embeddingsClient(ProviderModel $model, Realm $realm): EmbeddingsClient
    {
        $driver = $this->drivers->driver($model->provider->driver);

        if (! $driver instanceof EmbeddingsDriver) {
            throw $this->driverLacks($model, 'embeddings');
        }

        return new ModelEmbeddingsClient($driver, $model, $realm, $this->log);
    }

    /**
     * The error for a model whose provider's driver cannot do what the role needs.
     */
    private function driverLacks(ProviderModel $model, string $ability): ModelCapabilityMissing
    {
        return new ModelCapabilityMissing("Model \"{$model->name}\" runs on the \"{$model->provider->driver}\" driver, which cannot do {$ability}.");
    }

    /**
     * Whether the realm only allows local models, read from the database so a stale realm object cannot let an external model through.
     */
    private function localOnly(Realm $realm): bool
    {
        return $realm->local_models_only === true
            || (bool) Realm::query()->whereKey($realm->id)->value('local_models_only');
    }

    /**
     * Whether the model's provider keeps the data on this machine.
     */
    private function isLocal(ProviderModel $model): bool
    {
        return $model->provider->data_location === DataLocation::Local;
    }

    /**
     * The model when its provider is enabled, otherwise null.
     */
    private function enabled(?ProviderModel $model): ?ProviderModel
    {
        return $model?->provider->enabled ? $model : null;
    }
}
