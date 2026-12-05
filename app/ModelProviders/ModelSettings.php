<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ExternalModelRefused;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\Exceptions\ModelSettingRefused;
use App\ModelProviders\Exceptions\EmbeddingSwitchRefused;
use App\Models\EmbeddingSwitch;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Chooses the model per role, as a default and per realm, for global admins: only capable models of enabled providers, only local ones for local-only realms.
 */
class ModelSettings
{
    /**
     * Create the settings on top of the factory's model resolution and the embedding switches.
     */
    public function __construct(
        private readonly ModelClientFactory $models,
        private readonly EmbeddingSwitches $switches,
        private readonly LeavesThisMachine $leaves,
    ) {
    }

    /**
     * The settings of the defaults and every realm per role, with the selectable models, the notice on what leaves this machine and the embedding switch to show.
     */
    public function overview(): ModelSettingsOverview
    {
        $realms = Realm::query()->orderBy('name')->get();
        $entries = [];

        foreach ([null, ...$realms] as $realm) {
            foreach (ModelRole::cases() as $role) {
                $entries[ModelSettingsOverview::scopeKey($realm)][$role->value] = [
                    'model' => $this->currentModel($role, $realm),
                    'inherited' => $realm !== null && $this->followsDefault($realm, $role),
                    'selectable' => $this->selectable($role, $realm !== null && $this->localOnly($realm)),
                    'leaves' => $this->leaves->forRole($realm, $role),
                    'switch' => $realm !== null && $role === ModelRole::Embeddings ? $this->shownSwitch($realm) : null,
                ];
            }
        }

        return new ModelSettingsOverview($realms->all(), $entries);
    }

    /**
     * The models of enabled providers that have the role's capability, only local ones when asked, ordered by provider and name.
     *
     * @return Collection<int, ProviderModel>
     */
    private function selectable(ModelRole $role, bool $localOnly): Collection
    {
        return ProviderModel::query()
            ->select('provider_models.*')
            ->join('model_providers', 'model_providers.id', '=', 'provider_models.model_provider_id')
            ->where('provider_models.'.$role->requiredCapability()->value, true)
            ->where('model_providers.enabled', true)
            ->when($localOnly, fn ($query) => $query->where('model_providers.data_location', DataLocation::Local->value))
            ->orderBy('model_providers.name')
            ->orderBy('provider_models.name')
            ->with('provider')
            ->get();
    }

    /**
     * The realm's newest embedding switch when it is still open or failed (so it can be retried), else null.
     */
    private function shownSwitch(Realm $realm): ?EmbeddingSwitch
    {
        $switch = EmbeddingSwitch::query()->where('realm_id', $realm->id)->latest('id')->first();

        return $switch !== null && ($switch->status->isOpen() || $switch->status === EmbeddingSwitchStatus::Failed) ? $switch : null;
    }

    /**
     * Make the model the default for the role. A new embeddings default pins the old model on every realm that follows the default and searches with it (a local-only realm cannot use an external old default and simply moves on) and starts a switch per realm, except for local-only realms when the new model is external and realms that are already switching.
     *
     * @throws AuthorizationException
     * @throws ModelSettingRefused
     */
    public function setDefault(User $actor, ModelRole $role, ProviderModel $model): void
    {
        $this->authorize($actor);
        $this->assertSelectable($role, $model);

        $old = ModelRoleDefault::query()->where('role', $role)->first()?->providerModel;

        if ($role !== ModelRole::Embeddings || $old === null || $old->is($model)) {
            ModelRoleDefault::query()->updateOrCreate(['role' => $role], ['provider_model_id' => $model->id]);

            return;
        }

        DB::transaction(function () use ($actor, $model, $old): void {
            $realms = Realm::query()->orderBy('id')->get()->filter(fn (Realm $realm) => $this->followsDefault($realm, ModelRole::Embeddings)
                && $this->currentModel(ModelRole::Embeddings, $realm)?->is($old))->values();

            foreach ($realms as $realm) {
                RealmModelSetting::query()->updateOrCreate(
                    ['realm_id' => $realm->id, 'role' => ModelRole::Embeddings],
                    ['provider_model_id' => $old->id],
                );
            }

            ModelRoleDefault::query()->updateOrCreate(['role' => ModelRole::Embeddings], ['provider_model_id' => $model->id]);

            foreach ($realms as $realm) {
                if ($this->mayStartSwitch($realm, $model)) {
                    $this->switches->start($actor, $realm, $model);
                }
            }
        });
    }

    /**
     * Whether the realm uses the role default: it has no override, or the factory skips its override because the provider is disabled or the realm only allows local models.
     */
    private function followsDefault(Realm $realm, ModelRole $role): bool
    {
        $override = RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', $role)->first()?->providerModel;

        return $override === null
            || ! $override->provider->enabled
            || ($this->isExternal($override) && $this->localOnly($realm));
    }

    /**
     * Whether a pinned realm should move to the new embeddings default: not when it only allows local models and the model is external, nor while it is already switching.
     */
    private function mayStartSwitch(Realm $realm, ProviderModel $model): bool
    {
        if ($this->isExternal($model) && $this->localOnly($realm)) {
            return false;
        }

        return ! EmbeddingSwitch::query()->where('realm_id', $realm->id)->open()->exists();
    }

    /**
     * Make the model serve the role in the realm; null clears the override so the realm uses the default. An embeddings change starts a switch that re-embeds the realm's notes and returns it; the realm keeps its model until the switch is done.
     *
     * @throws AuthorizationException
     * @throws ModelSettingRefused
     * @throws EmbeddingSwitchRefused
     */
    public function setForRealm(User $actor, Realm $realm, ModelRole $role, ?ProviderModel $model): ?EmbeddingSwitch
    {
        $this->authorize($actor);

        if ($model === null) {
            return $this->clearForRealm($actor, $realm, $role);
        }

        $this->assertSelectable($role, $model);

        if ($this->isExternal($model) && $this->localOnly($realm)) {
            throw ModelSettingRefused::external($realm, $model);
        }

        if ($role === ModelRole::Embeddings) {
            return $this->switches->start($actor, $realm, $model);
        }

        RealmModelSetting::query()->updateOrCreate(
            ['realm_id' => $realm->id, 'role' => $role],
            ['provider_model_id' => $model->id],
        );

        return null;
    }

    /**
     * Clear the realm's override for the role; for embeddings on another model than the default, start a switch back to the default instead.
     *
     * @throws EmbeddingSwitchRefused
     */
    private function clearForRealm(User $actor, Realm $realm, ModelRole $role): ?EmbeddingSwitch
    {
        $default = ModelRoleDefault::query()->where('role', $role)->first()?->providerModel;

        if ($role === ModelRole::Embeddings && $default !== null && ! $this->currentModel($role, $realm)?->is($default)) {
            return $this->switches->start($actor, $realm, $default);
        }

        RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', $role)->delete();

        return null;
    }

    /**
     * The model that serves the role in the realm now, or by default without a realm; null when none resolves.
     */
    private function currentModel(ModelRole $role, ?Realm $realm): ?ProviderModel
    {
        try {
            return $this->models->model($role, $realm);
        } catch (ModelNotConfigured) {
            return null;
        }
    }

    /**
     * Allow the realm only local models, or lift that restriction.
     *
     * @throws AuthorizationException
     * @throws ModelSettingRefused while a role of the realm uses an external override, inherits an external default or switches to an external embeddings model
     */
    public function setLocalOnly(User $actor, Realm $realm, bool $localOnly): void
    {
        $this->authorize($actor);

        if ($localOnly) {
            $roles = $this->externalRoles($realm);

            if ($roles !== []) {
                throw ModelSettingRefused::externalRoles($realm, $roles);
            }
        }

        $realm->forceFill(['local_models_only' => $localOnly])->save();
    }

    /**
     * The roles of the realm that have an external override, enabled or not, resolve to an external model or, for embeddings, are switching to one.
     *
     * @return list<ModelRole>
     */
    private function externalRoles(Realm $realm): array
    {
        return array_values(array_filter(ModelRole::cases(), function (ModelRole $role) use ($realm): bool {
            $override = RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', $role)->first()?->providerModel;

            if ($override !== null && $this->isExternal($override)) {
                return true;
            }

            if ($role === ModelRole::Embeddings && $this->switchesToExternal($realm)) {
                return true;
            }

            try {
                return $this->isExternal($this->models->model($role, $realm));
            } catch (ExternalModelRefused) {
                return true;
            } catch (ModelNotConfigured) {
                return false;
            }
        }));
    }

    /**
     * Whether the realm has an open embedding switch whose target sends the data off this machine.
     */
    private function switchesToExternal(Realm $realm): bool
    {
        $target = EmbeddingSwitch::query()->where('realm_id', $realm->id)->open()->latest('id')->first()?->toModel;

        return $target !== null && $this->isExternal($target);
    }

    /**
     * Whether the model's provider sends the data off this machine.
     */
    private function isExternal(ProviderModel $model): bool
    {
        return $model->provider->data_location !== DataLocation::Local;
    }

    /**
     * Whether the realm only allows local models, read fresh from the database.
     */
    private function localOnly(Realm $realm): bool
    {
        return (bool) Realm::query()->whereKey($realm->id)->value('local_models_only');
    }

    /**
     * Refuse a model that lacks the role's capability or whose provider is disabled.
     *
     * @throws ModelSettingRefused
     */
    private function assertSelectable(ModelRole $role, ProviderModel $model): void
    {
        if (! $model->hasCapability($role->requiredCapability())) {
            throw ModelSettingRefused::missingCapability($role, $model, $role->requiredCapability());
        }

        if (! $model->provider->enabled) {
            throw ModelSettingRefused::disabledProvider($model);
        }
    }

    /**
     * Refuse anyone but a global admin.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $actor): void
    {
        if (! $actor->is_global_admin) {
            throw new AuthorizationException('Only global admins may change model settings.');
        }
    }
}
