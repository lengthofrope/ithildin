<?php

use App\ModelProviders\DataLocation;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\ModelProviders\DriverRegistry;
use App\ModelProviders\Drivers\AnthropicDriver;
use App\ModelProviders\Drivers\OpenAiCompatibleDriver;
use App\ModelProviders\ProviderAdministration;
use App\ModelProviders\ProviderChangeRefused;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/**
 * Valid attributes for a new OpenAI-compatible provider, with the given overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function providerAttributes(array $overrides = []): array
{
    return [
        'name' => 'Mistral EU',
        'driver' => 'openai_compatible',
        'base_url' => 'https://api.mistral.example/v1',
        'data_location' => 'eu',
        'api_key' => 'sk-secret-1234',
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->administration = app(ProviderAdministration::class);
});

it('creates a provider with its key, disabled by default', function () {
    $provider = $this->administration->create($this->admin, providerAttributes(['forwards_upstream' => true]));

    expect($provider->name)->toBe('Mistral EU')
        ->and($provider->driver)->toBe('openai_compatible')
        ->and($provider->base_url)->toBe('https://api.mistral.example/v1')
        ->and($provider->data_location)->toBe(DataLocation::Eu)
        ->and($provider->forwards_upstream)->toBeTrue()
        ->and($provider->enabled)->toBeFalse()
        ->and($provider->fresh()->api_key)->toBe('sk-secret-1234');
});

it('refuses a name that is already taken', function () {
    $this->administration->create($this->admin, providerAttributes(['name' => 'Ollama local']));
})->throws(ValidationException::class);

it('refuses a driver that is not registered', function () {
    $this->administration->create($this->admin, providerAttributes(['driver' => 'voyage']));
})->throws(ValidationException::class);

it('refuses a base URL that is not a URL', function () {
    $this->administration->create($this->admin, providerAttributes(['base_url' => 'not a url']));
})->throws(ValidationException::class);

it('refuses an unknown data location', function () {
    $this->administration->create($this->admin, providerAttributes(['data_location' => 'mars']));
})->throws(ValidationException::class);

it('keeps the stored key when the key is left blank on update', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $this->administration->update($this->admin, $provider, providerAttributes(['name' => 'Mistral', 'api_key' => '']));

    expect($provider->fresh()->name)->toBe('Mistral')
        ->and($provider->fresh()->api_key)->toBe('sk-secret-1234');
});

it('replaces the key when a new one is given on update', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $this->administration->update($this->admin, $provider, providerAttributes(['api_key' => 'sk-new-5678']));

    expect($provider->fresh()->api_key)->toBe('sk-new-5678');
});

it('clears the key when remove key is asked', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $this->administration->update($this->admin, $provider, providerAttributes(['api_key' => '', 'remove_key' => true]));

    expect($provider->fresh()->api_key)->toBeNull();
});

it('lets a provider keep its own name on update', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $this->administration->update($this->admin, $provider, providerAttributes(['base_url' => 'https://other.example/v1']));

    expect($provider->fresh()->base_url)->toBe('https://other.example/v1');
});

it('refuses to rename a provider to the name of another', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $this->administration->update($this->admin, $provider, providerAttributes(['name' => 'Anthropic']));
})->throws(ValidationException::class);

it('refuses create for a user who is not a global admin', function () {
    $this->administration->create(User::factory()->create(), providerAttributes());
})->throws(AuthorizationException::class);

it('refuses update for a user who is not a global admin', function () {
    $provider = ModelProvider::query()->where('name', 'Anthropic')->sole();

    $this->administration->update(User::factory()->create(), $provider, providerAttributes(['name' => 'Anthropic']));
})->throws(AuthorizationException::class);

it('adds a model with its capabilities', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $model = $this->administration->addModel($this->admin, $provider, [
        'name' => 'mistral-small',
        'structured_output' => true,
        'tool_calling' => true,
        'context_size' => 32000,
    ]);

    expect($model->model_provider_id)->toBe($provider->id)
        ->and($model->name)->toBe('mistral-small')
        ->and($model->structured_output)->toBeTrue()
        ->and($model->tool_calling)->toBeTrue()
        ->and($model->embeddings)->toBeFalse()
        ->and($model->context_size)->toBe(32000);
});

it('adds an embeddings model with dimensions and prefixes', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $model = $this->administration->addModel($this->admin, $provider, [
        'name' => 'mistral-embed',
        'embeddings' => true,
        'dimensions' => 1024,
        'document_prefix' => 'passage: ',
        'query_prefix' => 'query: ',
    ]);

    expect($model->embeddings)->toBeTrue()
        ->and($model->dimensions)->toBe(1024)
        ->and($model->document_prefix)->toBe('passage: ')
        ->and($model->query_prefix)->toBe('query: ');
});

it('refuses an embeddings model without dimensions', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $this->administration->addModel($this->admin, $provider, ['name' => 'mistral-embed', 'embeddings' => true]);
})->throws(ValidationException::class);

it('refuses an embeddings model on a driver that cannot embed', function () {
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), [
        'openai_compatible' => OpenAiCompatibleDriver::class,
        'anthropic' => AnthropicDriver::class,
    ]));
    $provider = ModelProvider::query()->where('name', 'Anthropic')->sole();

    expect(fn () => app(ProviderAdministration::class)->addModel($this->admin, $provider, [
        'name' => 'claude-embed',
        'embeddings' => true,
        'dimensions' => 1024,
    ]))->toThrow(ValidationException::class, 'cannot embed');
});

it('refuses a model name the provider already has', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());
    $this->administration->addModel($this->admin, $provider, ['name' => 'mistral-small']);

    $this->administration->addModel($this->admin, $provider, ['name' => 'mistral-small']);
})->throws(ValidationException::class);

it('updates a model and its capability flags', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());
    $model = $this->administration->addModel($this->admin, $provider, ['name' => 'mistral-small', 'tool_calling' => true]);

    $this->administration->updateModel($this->admin, $model, ['name' => 'mistral-small', 'tool_calling' => false, 'structured_output' => true]);

    expect($model->fresh()->tool_calling)->toBeFalse()
        ->and($model->fresh()->structured_output)->toBeTrue();
});

it('deletes a model that was never used', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());
    $model = $this->administration->addModel($this->admin, $provider, ['name' => 'mistral-small']);

    $this->administration->deleteModel($this->admin, $model);

    expect(ProviderModel::query()->whereKey($model->id)->exists())->toBeFalse();
});

it('refuses to delete a model in use and names why', function () {
    $model = ProviderModel::query()->where('embeddings', true)->sole();

    expect(fn () => $this->administration->deleteModel($this->admin, $model))
        ->toThrow(ProviderChangeRefused::class, 'Default model for the embeddings role.');

    expect(ProviderModel::query()->whereKey($model->id)->exists())->toBeTrue();
});

it('refuses model changes for a user who is not a global admin', function () {
    $model = ProviderModel::query()->where('embeddings', true)->sole();

    $this->administration->updateModel(User::factory()->create(), $model, ['name' => 'other']);
})->throws(AuthorizationException::class);

it('enables and disables a provider', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());

    $this->administration->enable($this->admin, $provider);
    expect($provider->fresh()->enabled)->toBeTrue();

    $this->administration->disable($this->admin, $provider);
    expect($provider->fresh()->enabled)->toBeFalse();
});

it('refuses to disable a provider that holds a role default', function () {
    $provider = ModelProvider::query()->where('name', 'Ollama local')->sole();

    expect(fn () => $this->administration->disable($this->admin, $provider))
        ->toThrow(ProviderChangeRefused::class, 'Default model for the embeddings role.');

    expect($provider->fresh()->enabled)->toBeTrue();
});

it('disables a provider used only by realm overrides, after which those realms use the defaults', function () {
    $provider = $this->administration->create($this->admin, providerAttributes());
    $model = $this->administration->addModel($this->admin, $provider, ['name' => 'mistral-small', 'structured_output' => true, 'tool_calling' => true]);
    $this->administration->enable($this->admin, $provider);
    $realm = Realm::factory()->create();
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => ModelRole::Query, 'provider_model_id' => $model->id]);
    $factory = app(ModelClientFactory::class);
    expect($factory->model(ModelRole::Query, $realm)->is($model))->toBeTrue();

    $this->administration->disable($this->admin, $provider);

    expect($provider->fresh()->enabled)->toBeFalse()
        ->and($factory->model(ModelRole::Query, $realm)->is(ModelRoleDefault::query()->where('role', ModelRole::Query)->sole()->providerModel))->toBeTrue();
});

it('refuses enable and disable for a user who is not a global admin', function () {
    $provider = ModelProvider::query()->where('name', 'Anthropic')->sole();

    $this->administration->enable(User::factory()->create(), $provider);
})->throws(AuthorizationException::class);
