<?php

use App\Models\ModelProvider;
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
        'name' => 'OpenRouter EU',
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
