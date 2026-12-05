<?php

use App\ModelProviders\DataLocation;
use App\ModelProviders\ModelRole;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Run the seed migration's up() once more against the current database.
 */
function runOllamaSeedAgain(): void
{
    (require database_path('migrations/2026_12_04_200001_seed_ollama_local_provider.php'))->up();
}

it('seeds Ollama local as an enabled local provider', function () {
    $provider = ModelProvider::query()->where('name', 'Ollama local')->sole();

    expect($provider->driver)->toBe('ollama')
        ->and($provider->base_url)->toBe(config('ithildin.ollama.base_url'))
        ->and($provider->enabled)->toBeTrue()
        ->and($provider->data_location)->toBe(DataLocation::Local)
        ->and($provider->api_key)->toBeNull();
});

it('seeds the configured embeddings model with its dimension and prefixes', function () {
    $model = ProviderModel::query()->where('name', config('ithildin.ollama.embedding_model'))->sole();

    expect($model->embeddings)->toBeTrue()
        ->and($model->dimensions)->toBe(config('ithildin.ollama.embedding_dimensions'))
        ->and($model->document_prefix)->toBe('search_document: ')
        ->and($model->query_prefix)->toBe('search_query: ')
        ->and($model->structured_output)->toBeFalse()
        ->and($model->tool_calling)->toBeFalse();
});

it('seeds the configured chat model with structured output, tool calling and its context size', function () {
    $model = ProviderModel::query()->where('name', config('ithildin.ollama.chat_model'))->sole();

    expect($model->embeddings)->toBeFalse()
        ->and($model->structured_output)->toBeTrue()
        ->and($model->tool_calling)->toBeTrue()
        ->and($model->context_size)->toBe(config('ithildin.ollama.chat_context_size'));
});

it('makes Ollama local the default for every role', function () {
    $defaults = ModelRoleDefault::query()->with('providerModel')->get()->keyBy(fn ($default) => $default->role->value);

    expect($defaults->keys()->sort()->values()->all())->toBe(['embeddings', 'extraction', 'query'])
        ->and($defaults['embeddings']->providerModel->name)->toBe(config('ithildin.ollama.embedding_model'))
        ->and($defaults['query']->providerModel->name)->toBe(config('ithildin.ollama.chat_model'))
        ->and($defaults['extraction']->providerModel->name)->toBe(config('ithildin.ollama.chat_model'));
});

it('adds nothing when the provider is already there', function () {
    runOllamaSeedAgain();

    expect(ModelProvider::query()->where('name', 'Ollama local')->count())->toBe(1)
        ->and(ProviderModel::query()->count())->toBe(2)
        ->and(ModelRoleDefault::query()->count())->toBe(3);
});

it('keeps role defaults an admin already chose', function () {
    $other = ProviderModel::query()->create([
        'model_provider_id' => ModelProvider::query()->where('name', 'Ollama local')->sole()->id,
        'name' => 'llama3.1:8b',
        'structured_output' => true,
        'tool_calling' => true,
    ]);
    ModelRoleDefault::query()->where('role', ModelRole::Query)->update(['provider_model_id' => $other->id]);

    runOllamaSeedAgain();

    expect(ModelRoleDefault::query()->where('role', ModelRole::Query)->sole()->provider_model_id)->toBe($other->id);
});
