<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelSettingRefused;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Chooses the model per role, as a default and per realm, for global admins: only capable models of enabled providers, only local ones for local-only realms.
 */
class ModelSettings
{
    /**
     * Make the model the default for the role.
     *
     * @throws AuthorizationException
     * @throws ModelSettingRefused
     */
    public function setDefault(User $actor, ModelRole $role, ProviderModel $model): void
    {
        $this->authorize($actor);
        $this->assertSelectable($role, $model);

        ModelRoleDefault::query()->updateOrCreate(['role' => $role], ['provider_model_id' => $model->id]);
    }

    /**
     * Make the model serve the role in the realm; null clears the override so the realm uses the default.
     *
     * @throws AuthorizationException
     * @throws ModelSettingRefused
     */
    public function setForRealm(User $actor, Realm $realm, ModelRole $role, ?ProviderModel $model): void
    {
        $this->authorize($actor);

        if ($model === null) {
            RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', $role)->delete();

            return;
        }

        $this->assertSelectable($role, $model);

        RealmModelSetting::query()->updateOrCreate(
            ['realm_id' => $realm->id, 'role' => $role],
            ['provider_model_id' => $model->id],
        );
    }

    /**
     * Allow the realm only local models, or lift that restriction.
     *
     * @throws AuthorizationException
     */
    public function setLocalOnly(User $actor, Realm $realm, bool $localOnly): void
    {
        $this->authorize($actor);

        $realm->forceFill(['local_models_only' => $localOnly])->save();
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
