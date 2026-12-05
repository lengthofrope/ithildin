<?php

use App\ModelProviders\Exceptions\ExternalModelRefused;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\ModelCall;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Create an enabled provider at the given location with one chat model that can do everything a chat role needs, plus embeddings.
 */
function locatedModel(string $location, string $name): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => "Provider {$name}",
        'driver' => $location === 'local' ? 'ollama' : 'openai_compatible',
        'base_url' => "https://{$name}.example",
        'enabled' => true,
        'data_location' => $location,
    ]);

    return ProviderModel::query()->create([
        'model_provider_id' => $provider->id,
        'name' => $name,
        'embeddings' => true,
        'dimensions' => 768,
        'structured_output' => true,
        'tool_calling' => true,
    ]);
}

/**
 * Write a realm override straight into the table, bypassing every setting check.
 */
function overrideStraightInDatabase(Realm $realm, ModelRole $role, ProviderModel $model): void
{
    DB::table('realm_model_settings')->insert([
        'realm_id' => $realm->id,
        'role' => $role->value,
        'provider_model_id' => $model->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Make the model the default for every role straight in the table.
 */
function defaultEverywhere(ProviderModel $model): void
{
    DB::table('model_role_defaults')->update(['provider_model_id' => $model->id]);
}

/**
 * The model the seed made the default for the role.
 */
function seededDefault(ModelRole $role): ProviderModel
{
    return ModelRoleDefault::query()->where('role', $role)->sole()->providerModel;
}

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    DB::table('realms')->where('id', $this->realm->id)->update(['local_models_only' => true]);
    $this->realm->refresh();
    $this->factory = app(ModelClientFactory::class);
});

it('skips an override on an eu provider and uses the local default', function () {
    overrideStraightInDatabase($this->realm, ModelRole::Query, locatedModel('eu', 'eu-chat'));

    expect($this->factory->chat(ModelRole::Query, $this->realm)->model()->id)->toBe(seededDefault(ModelRole::Query)->id);
});

it('skips an override on a us provider for every role', function () {
    $us = locatedModel('us', 'us-all');

    foreach (ModelRole::cases() as $role) {
        overrideStraightInDatabase($this->realm, $role, $us);
    }

    expect($this->factory->embeddings($this->realm)->model()->id)->toBe(seededDefault(ModelRole::Embeddings)->id)
        ->and($this->factory->chat(ModelRole::Query, $this->realm)->model()->id)->toBe(seededDefault(ModelRole::Query)->id)
        ->and($this->factory->chat(ModelRole::Extraction, $this->realm)->model()->id)->toBe(seededDefault(ModelRole::Extraction)->id);
});

it('lets a local override win', function () {
    $local = locatedModel('local', 'local-chat');
    overrideStraightInDatabase($this->realm, ModelRole::Query, $local);

    expect($this->factory->chat(ModelRole::Query, $this->realm)->model()->id)->toBe($local->id);
});

it('refuses an external default for chat and embeddings without calling the model', function () {
    defaultEverywhere(locatedModel('eu', 'eu-default'));

    expect(fn () => $this->factory->chat(ModelRole::Query, $this->realm))->toThrow(ExternalModelRefused::class)
        ->and(fn () => $this->factory->chat(ModelRole::Extraction, $this->realm))->toThrow(ExternalModelRefused::class)
        ->and(fn () => $this->factory->embeddings($this->realm))->toThrow(ExternalModelRefused::class)
        ->and($this->fakeModels()->chatRequests())->toBe([])
        ->and($this->fakeModels()->embedRequests())->toBe([])
        ->and(ModelCall::query()->count())->toBe(0);
});

it('names the realm, role, model and location when it refuses', function () {
    defaultEverywhere(locatedModel('us', 'us-default'));

    $this->factory->chat(ModelRole::Query, $this->realm);
})->throws(ExternalModelRefused::class, 'only allows local models, but the query role resolves to "us-default" (us)');

it('refuses an external default when the external override is skipped as well', function () {
    defaultEverywhere(locatedModel('us', 'us-default'));
    overrideStraightInDatabase($this->realm, ModelRole::Query, locatedModel('eu', 'eu-override'));

    $this->factory->chat(ModelRole::Query, $this->realm);
})->throws(ExternalModelRefused::class, 'us-default');

it('refuses an external default when the local override is disabled', function () {
    defaultEverywhere(locatedModel('eu', 'eu-default'));
    $local = locatedModel('local', 'local-chat');
    overrideStraightInDatabase($this->realm, ModelRole::Query, $local);
    $local->provider->update(['enabled' => false]);

    $this->factory->chat(ModelRole::Query, $this->realm);
})->throws(ExternalModelRefused::class);

it('is a ModelNotConfigured so callers that fall back on a missing model keep working', function () {
    defaultEverywhere(locatedModel('eu', 'eu-default'));

    $this->factory->embeddings($this->realm);
})->throws(ModelNotConfigured::class);

it('reads the flag from the database even when the realm object is stale', function () {
    $stale = Realm::factory()->create();
    DB::table('realms')->where('id', $stale->id)->update(['local_models_only' => true]);
    overrideStraightInDatabase($stale, ModelRole::Query, locatedModel('eu', 'eu-chat'));

    expect($stale->local_models_only)->not->toBeTrue()
        ->and($this->factory->chat(ModelRole::Query, $stale)->model()->id)->toBe(seededDefault(ModelRole::Query)->id);
});

it('still hands out external models to a realm without the flag', function () {
    $open = Realm::factory()->create();
    $eu = locatedModel('eu', 'eu-chat');
    overrideStraightInDatabase($open, ModelRole::Query, $eu);
    defaultEverywhere(locatedModel('us', 'us-default'));

    expect($this->factory->chat(ModelRole::Query, $open)->model()->id)->toBe($eu->id)
        ->and($this->factory->embeddings($open)->model()->name)->toBe('us-default');
});
