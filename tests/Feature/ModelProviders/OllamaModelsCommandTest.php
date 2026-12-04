<?php

use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

/**
 * Add a provider with the given driver and enabled flag, offering the given model names.
 *
 * @param  list<string>  $names
 */
function providerOffering(string $name, string $driver, bool $enabled, array $names): void
{
    $provider = ModelProvider::create(['name' => $name, 'driver' => $driver, 'base_url' => "http://{$name}:11434", 'enabled' => $enabled, 'data_location' => 'local']);

    foreach ($names as $model) {
        ProviderModel::create(['model_provider_id' => $provider->id, 'name' => $model]);
    }
}

/**
 * The lines ithildin:ollama-models prints.
 *
 * @return list<string>
 */
function ollamaModelLines(): array
{
    expect(Artisan::call('ithildin:ollama-models'))->toBe(0);

    return array_values(array_filter(explode("\n", Artisan::output()), fn (string $line): bool => trim($line) !== ''));
}

it('prints the seeded Ollama models one name per line', function () {
    expect(ollamaModelLines())->toBe([
        config('ithildin.ollama.embedding_model'),
        config('ithildin.ollama.chat_model'),
    ]);
});

it('leaves out disabled providers, other drivers and duplicate names', function () {
    providerOffering('second', 'ollama', true, ['llama3.2:3b', config('ithildin.ollama.chat_model')]);
    providerOffering('disabled', 'ollama', false, ['mistral:7b']);
    providerOffering('remote', 'openai_compatible', true, ['gpt-x']);

    expect(ollamaModelLines())->toBe([
        config('ithildin.ollama.embedding_model'),
        config('ithildin.ollama.chat_model'),
        'llama3.2:3b',
    ]);
});
