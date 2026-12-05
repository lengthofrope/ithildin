<?php

use App\ModelProviders\DataLocation;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Run the external provider seed migration's up() once more against the current database.
 */
function runExternalProviderSeedAgain(): void
{
    (require database_path('migrations/2026_12_05_902300_seed_external_provider_records.php'))->up();
}

it('seeds OpenRouter EU as a disabled openai_compatible provider in the eu that forwards upstream', function () {
    $provider = ModelProvider::query()->where('name', 'OpenRouter EU')->sole();

    expect($provider->driver)->toBe('openai_compatible')
        ->and($provider->base_url)->toBe('https://eu.openrouter.ai/api/v1')
        ->and($provider->enabled)->toBeFalse()
        ->and($provider->data_location)->toBe(DataLocation::Eu)
        ->and($provider->forwards_upstream)->toBeTrue()
        ->and($provider->api_key)->toBeNull()
        ->and($provider->models()->count())->toBe(0);
});

it('seeds Anthropic as a disabled anthropic provider in the us', function () {
    $provider = ModelProvider::query()->where('name', 'Anthropic')->sole();

    expect($provider->driver)->toBe('anthropic')
        ->and($provider->base_url)->toBe('https://api.anthropic.com')
        ->and($provider->enabled)->toBeFalse()
        ->and($provider->data_location)->toBe(DataLocation::Us)
        ->and($provider->forwards_upstream)->toBeFalse()
        ->and($provider->api_key)->toBeNull()
        ->and($provider->models()->count())->toBe(0);
});

it('leaves the role defaults on Ollama local', function () {
    $providers = ModelRoleDefault::query()->with('providerModel.provider')->get()
        ->map(fn ($default) => $default->providerModel->provider->name)
        ->unique()->values()->all();

    expect($providers)->toBe(['Ollama local']);
});

it('adds nothing when providers of those names already exist', function () {
    ModelProvider::query()->where('name', 'Anthropic')->update(['base_url' => 'https://proxy.example', 'enabled' => true]);

    runExternalProviderSeedAgain();

    expect(ModelProvider::query()->count())->toBe(3)
        ->and(ModelProvider::query()->where('name', 'Anthropic')->sole()->base_url)->toBe('https://proxy.example')
        ->and(ModelProvider::query()->where('name', 'Anthropic')->sole()->enabled)->toBeTrue();
});

it('adds only the missing record when one of them was removed', function () {
    ModelProvider::query()->where('name', 'OpenRouter EU')->delete();

    runExternalProviderSeedAgain();

    expect(ModelProvider::query()->where('name', 'OpenRouter EU')->count())->toBe(1)
        ->and(ModelProvider::query()->where('name', 'Anthropic')->count())->toBe(1);
});
