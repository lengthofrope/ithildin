<?php

use App\ModelProviders\ModelRole;
use App\ModelProviders\ToolCall;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;

/**
 * Point the realm's query role at a new enabled model on a provider at the given data location.
 *
 * @param array<string, mixed> $capabilities capability flags of the model
 */
function agentQueryModel(Realm $realm, string $location, array $capabilities = ['tool_calling' => true, 'structured_output' => true]): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => "Query provider {$location} ".uniqid(),
        'driver' => 'ollama',
        'base_url' => 'http://elsewhere:11434',
        'enabled' => true,
        'data_location' => $location,
    ]);
    $model = ProviderModel::query()->create(['model_provider_id' => $provider->id, 'name' => 'query-'.uniqid(), 'context_size' => 8192, ...$capabilities]);
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => ModelRole::Query, 'provider_model_id' => $model->id]);

    return $model;
}

/**
 * A tool call with a generated id.
 *
 * @param array<string, mixed> $arguments
 */
function agentCall(string $name, array $arguments = []): ToolCall
{
    static $counter = 0;

    return new ToolCall('call_'.++$counter, $name, $arguments);
}
