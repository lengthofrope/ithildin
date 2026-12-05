<?php

use App\Models\ModelProvider;
use App\Models\ProviderCheck;
use App\Models\Realm;
use App\Realms\RealmColumnAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('creates the provider tables and keeps the realm column rule', function () {
    foreach (['model_providers', 'provider_models', 'model_role_defaults', 'realm_model_settings', 'model_calls'] as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    expect(app(RealmColumnAudit::class)->violations())->toBe([]);
});

it('treats only the provider catalogue as global tables', function () {
    expect(config('ithildin.global_tables'))
        ->toContain('model_providers', 'provider_models', 'model_role_defaults')
        ->not->toContain('realm_model_settings', 'model_calls');
});

it('stores the provider api key encrypted', function () {
    $provider = ModelProvider::query()->create([
        'name' => 'Encrypted router',
        'driver' => 'openai_compatible',
        'base_url' => 'https://eu.openrouter.ai/api/v1',
        'api_key' => 'sk-secret',
        'enabled' => false,
        'data_location' => 'eu',
    ]);

    $raw = DB::table('model_providers')->where('id', $provider->id)->value('api_key');

    expect($raw)->not->toBe('sk-secret')
        ->and($provider->fresh()->api_key)->toBe('sk-secret')
        ->and($provider->toArray())->not->toHaveKey('api_key');
});

it('adds forwards_upstream to providers and local_models_only to realms, both false by default', function () {
    $provider = ModelProvider::query()->create([
        'name' => 'Remote Ollama',
        'driver' => 'ollama',
        'base_url' => 'http://remote:11434',
        'enabled' => true,
        'data_location' => 'local',
    ]);
    $realm = Realm::factory()->create();

    expect($provider->fresh()->forwards_upstream)->toBeFalse()
        ->and(ModelProvider::query()->where('name', 'Ollama local')->sole()->forwards_upstream)->toBeFalse()
        ->and($realm->fresh()->local_models_only)->toBeFalse();
});

it('casts forwards_upstream and local_models_only to booleans and lets them be set', function () {
    $provider = ModelProvider::query()->create([
        'name' => 'Router',
        'driver' => 'openai_compatible',
        'base_url' => 'https://router.example/api/v1',
        'enabled' => false,
        'data_location' => 'eu',
        'forwards_upstream' => true,
    ]);
    $realm = Realm::factory()->create();
    $realm->forceFill(['local_models_only' => true])->save();

    expect($provider->fresh()->forwards_upstream)->toBeTrue()
        ->and($realm->fresh()->local_models_only)->toBeTrue();
});

it('keeps provider checks in a global table that is deleted with its provider', function () {
    $provider = ModelProvider::query()->create([
        'name' => 'Spare Ollama',
        'driver' => 'ollama',
        'base_url' => 'http://spare:11434',
        'enabled' => true,
        'data_location' => 'local',
    ]);
    $model = $provider->models()->create(['name' => 'qwen3:4b', 'structured_output' => true]);

    $check = ProviderCheck::query()->create([
        'model_provider_id' => $provider->id,
        'provider_model_id' => $model->id,
        'kind' => ProviderCheck::KIND_TOKENS_PER_SECOND,
        'succeeded' => true,
        'message' => null,
        'duration_ms' => 1250,
        'tokens_per_second' => 21.5,
    ]);

    expect(config('ithildin.global_tables'))->toContain('provider_checks')
        ->and(app(RealmColumnAudit::class)->violations())->toBe([])
        ->and($check->fresh()->succeeded)->toBeTrue()
        ->and($check->fresh()->tokens_per_second)->toBe(21.5)
        ->and($check->fresh()->created_at)->not->toBeNull()
        ->and($check->provider->is($provider))->toBeTrue()
        ->and($check->providerModel->is($model))->toBeTrue();

    $provider->delete();

    expect(ProviderCheck::query()->count())->toBe(0);
});

it('records a provider test without a model', function () {
    $provider = ModelProvider::query()->where('name', 'Ollama local')->sole();

    $check = ProviderCheck::query()->create([
        'model_provider_id' => $provider->id,
        'kind' => ProviderCheck::KIND_TEST,
        'succeeded' => false,
        'message' => 'The provider refused the API key (HTTP 401)',
        'duration_ms' => 80,
    ]);

    expect($check->fresh()->provider_model_id)->toBeNull()
        ->and($check->fresh()->tokens_per_second)->toBeNull()
        ->and($check->fresh()->message)->toBe('The provider refused the API key (HTTP 401)');
});
