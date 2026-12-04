<?php

use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Run the context size migration's up() once more against the current database.
 */
function runLowerOllamaContextSize(): void
{
    (require database_path('migrations/2026_12_04_400000_lower_seeded_ollama_chat_context_size.php'))->up();
}

/**
 * The chat model seeded with Ollama local.
 */
function seededOllamaChatModel(): ProviderModel
{
    return ProviderModel::query()->where('name', config('ithildin.ollama.chat_model'))->sole();
}

it('lowers the seeded chat model from the old 32768 default to the configured context size', function () {
    seededOllamaChatModel()->update(['context_size' => 32768]);

    runLowerOllamaContextSize();

    expect(seededOllamaChatModel()->context_size)->toBe(config('ithildin.ollama.chat_context_size'));
});

it('keeps a context size an admin already changed', function () {
    seededOllamaChatModel()->update(['context_size' => 16384]);

    runLowerOllamaContextSize();

    expect(seededOllamaChatModel()->context_size)->toBe(16384);
});

it('leaves models of other providers alone', function () {
    $provider = ModelProvider::query()->create(['name' => 'Remote', 'driver' => 'ollama', 'base_url' => 'http://remote:11434', 'enabled' => true, 'data_location' => 'local']);
    $model = ProviderModel::query()->create(['model_provider_id' => $provider->id, 'name' => 'big', 'structured_output' => true, 'context_size' => 32768]);

    runLowerOllamaContextSize();

    expect($model->refresh()->context_size)->toBe(32768);
});
