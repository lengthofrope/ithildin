<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\EmbeddingSwitchRefused;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\Models\EmbeddingSwitch;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Starts and retries embedding switches: a realm moves to another embeddings model only after a background job has embedded all its notes with it (ADR-024).
 */
class EmbeddingSwitches
{
    /**
     * @param ModelClientFactory $models Resolves the model the realm searches with now.
     */
    public function __construct(private readonly ModelClientFactory $models)
    {
    }

    /**
     * Start moving the realm to the model and queue the job that re-embeds its notes; the realm keeps its current model until the job is done.
     *
     * @throws EmbeddingSwitchRefused for a model without embeddings, a model on a disabled provider, the realm's current model, an external model for a local-only realm or a realm that is already switching
     */
    public function start(User $actor, Realm $realm, ProviderModel $model): EmbeddingSwitch
    {
        if (! $model->hasCapability(ModelCapability::Embeddings)) {
            throw EmbeddingSwitchRefused::noEmbeddings($model);
        }

        if (! $model->provider->enabled) {
            throw EmbeddingSwitchRefused::disabled($model);
        }

        $current = $this->currentModel($realm);

        if ($current?->is($model)) {
            throw EmbeddingSwitchRefused::alreadyCurrent($realm, $model);
        }

        if ($model->provider->data_location !== DataLocation::Local && $this->localOnly($realm)) {
            throw EmbeddingSwitchRefused::external($realm, $model);
        }

        return DB::transaction(function () use ($actor, $realm, $model, $current): EmbeddingSwitch {
            Realm::query()->whereKey($realm->id)->lockForUpdate()->value('id');

            if (EmbeddingSwitch::query()->where('realm_id', $realm->id)->open()->exists()) {
                throw EmbeddingSwitchRefused::alreadySwitching($realm);
            }

            $switch = EmbeddingSwitch::query()->create([
                'realm_id' => $realm->id,
                'from_provider_model_id' => $current?->id,
                'to_provider_model_id' => $model->id,
                'status' => EmbeddingSwitchStatus::Queued,
                'actor_id' => $actor->id,
            ]);

            SwitchRealmEmbeddings::dispatch($switch->id);

            return $switch;
        });
    }

    /**
     * Queue a failed switch again; the job embeds only the notes that still have no chunks of the target, and the realm keeps its current model until it is done.
     *
     * @throws EmbeddingSwitchRefused for a switch that did not fail, one a newer switch of the realm replaced, or an external target for a realm that became local-only
     */
    public function retry(EmbeddingSwitch $switch): EmbeddingSwitch
    {
        return DB::transaction(function () use ($switch): EmbeddingSwitch {
            $realm = $switch->realm;
            Realm::query()->whereKey($realm->id)->lockForUpdate()->value('id');
            $switch->refresh();

            if ($switch->status !== EmbeddingSwitchStatus::Failed) {
                throw EmbeddingSwitchRefused::notFailed();
            }

            if (EmbeddingSwitch::query()->where('realm_id', $realm->id)->where('id', '>', $switch->id)->exists()) {
                throw EmbeddingSwitchRefused::superseded($realm);
            }

            if ($switch->toModel->provider->data_location !== DataLocation::Local && $this->localOnly($realm)) {
                throw EmbeddingSwitchRefused::external($realm, $switch->toModel);
            }

            $switch->update([
                'status' => EmbeddingSwitchStatus::Queued,
                'failed' => 0,
                'error' => null,
                'finished_at' => null,
            ]);

            SwitchRealmEmbeddings::dispatch($switch->id);

            return $switch;
        });
    }

    /**
     * The model the realm searches with now, or null when none resolves.
     */
    private function currentModel(Realm $realm): ?ProviderModel
    {
        try {
            return $this->models->model(ModelRole::Embeddings, $realm);
        } catch (ModelNotConfigured) {
            return null;
        }
    }

    /**
     * Whether the realm only allows local models, read fresh from the database.
     */
    private function localOnly(Realm $realm): bool
    {
        return (bool) Realm::query()->whereKey($realm->id)->value('local_models_only');
    }
}
