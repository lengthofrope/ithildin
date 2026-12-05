<?php

namespace App\ModelProviders;

use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Support\Facades\DB;

/**
 * Tells why a provider or model is in use: role defaults, realm settings, open embedding switches and history in model_calls, note_embeddings and eval_runs.
 */
class ProviderUsage
{
    /**
     * The reasons the provider is in use, empty when it may be deleted.
     *
     * @return list<string>
     */
    public function reasons(ModelProvider $provider): array
    {
        return $this->reasonsFor($provider->models()->pluck('id')->all());
    }

    /**
     * The reasons the model is in use, empty when it may be deleted.
     *
     * @return list<string>
     */
    public function modelReasons(ProviderModel $model): array
    {
        return $this->reasonsFor([$model->id]);
    }

    /**
     * The reasons for the given model ids.
     *
     * @param  list<int>  $modelIds
     * @return list<string>
     */
    private function reasonsFor(array $modelIds): array
    {
        if ($modelIds === []) {
            return [];
        }

        return [
            ...$this->roleDefaults($modelIds),
            ...$this->realmSettings($modelIds),
            ...$this->openSwitches($modelIds),
            ...$this->historyReasons($modelIds),
        ];
    }

    /**
     * The role defaults the provider's models hold, which keep it from being disabled.
     *
     * @return list<string>
     */
    public function defaultReasons(ModelProvider $provider): array
    {
        return $this->roleDefaults($provider->models()->pluck('id')->all());
    }

    /**
     * The role defaults that point at the models.
     *
     * @param  list<int>  $modelIds
     * @return list<string>
     */
    private function roleDefaults(array $modelIds): array
    {
        return DB::table('model_role_defaults')
            ->whereIn('provider_model_id', $modelIds)
            ->orderBy('role')
            ->pluck('role')
            ->map(fn (string $role) => "Default model for the {$role} role.")
            ->all();
    }

    /**
     * The realm settings that point at the models.
     *
     * @param  list<int>  $modelIds
     * @return list<string>
     */
    private function realmSettings(array $modelIds): array
    {
        return DB::table('realm_model_settings')
            ->join('realms', 'realms.id', '=', 'realm_model_settings.realm_id')
            ->whereIn('realm_model_settings.provider_model_id', $modelIds)
            ->orderBy('realms.name')
            ->orderBy('realm_model_settings.role')
            ->get(['realms.name', 'realm_model_settings.role'])
            ->map(fn (object $row) => "Model for the {$row->role} role in realm \"{$row->name}\".")
            ->all();
    }

    /**
     * The queued or running embedding switches that move a realm from or to one of the models.
     *
     * @param  list<int>  $modelIds
     * @return list<string>
     */
    private function openSwitches(array $modelIds): array
    {
        return DB::table('embedding_switches')
            ->join('realms', 'realms.id', '=', 'embedding_switches.realm_id')
            ->whereIn('embedding_switches.status', EmbeddingSwitchStatus::openValues())
            ->where(fn ($query) => $query
                ->whereIn('embedding_switches.from_provider_model_id', $modelIds)
                ->orWhereIn('embedding_switches.to_provider_model_id', $modelIds))
            ->orderBy('realms.name')
            ->distinct()
            ->pluck('realms.name')
            ->map(fn (string $name) => "Open embedding switch in realm \"{$name}\".")
            ->all();
    }

    /**
     * The history rows that reference the models, as counts.
     *
     * @param  list<int>  $modelIds
     * @return list<string>
     */
    private function historyReasons(array $modelIds): array
    {
        $counts = [
            ['logged model call', 'logged model calls', DB::table('model_calls')->whereIn('provider_model_id', $modelIds)->count()],
            ['note embedded with its models', 'notes embedded with its models', DB::table('note_embeddings')->whereIn('provider_model_id', $modelIds)->count()],
            ['eval run', 'eval runs', DB::table('eval_runs')
                ->where(fn ($query) => $query->whereIn('embedding_model_id', $modelIds)->orWhereIn('query_model_id', $modelIds))
                ->count()],
        ];

        $reasons = [];

        foreach ($counts as [$one, $many, $count]) {
            if ($count > 0) {
                $reasons[] = $count === 1 ? "1 {$one}." : "{$count} {$many}.";
            }
        }

        return $reasons;
    }
}
