<?php

use App\ModelProviders\DriverRegistry;
use App\ModelProviders\Drivers\OpenAiCompatibleDriver;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ProviderTester;
use App\Models\ModelCall;
use App\Models\ModelProvider;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Create a disabled OpenAI-compatible provider with a key and the given models.
 *
 * @param  list<array<string, mixed>>  $models
 */
function testedProvider(array $models = []): ModelProvider
{
    $provider = ModelProvider::query()->create([
        'name' => 'Tested provider',
        'driver' => 'openai_compatible',
        'base_url' => 'https://tested.example/v1',
        'api_key' => 'sk-wrong-key',
        'enabled' => false,
        'data_location' => 'eu',
    ]);

    foreach ($models as $model) {
        ProviderModel::query()->create(['model_provider_id' => $provider->id, ...$model]);
    }

    return $provider;
}

/**
 * Resolve the tester on top of the real OpenAI-compatible driver, so faked HTTP decides the outcome.
 */
function testerWithRealDriver(): ProviderTester
{
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), ['openai_compatible' => OpenAiCompatibleDriver::class]));

    return app(ProviderTester::class);
}

it('checks the connection, asks the first chat model to reply OK and records the check', function () {
    $provider = testedProvider([
        ['name' => 'embedder', 'embeddings' => true, 'dimensions' => 8],
        ['name' => 'chatter', 'structured_output' => true],
    ]);
    $this->fakeModels()->replyWith('OK');

    $result = app(ProviderTester::class)->test($provider);

    expect($result->succeeded)->toBeTrue()
        ->and($result->message)->toBe('Connected. Model "chatter" replied: OK')
        ->and($this->fakeModels()->chatRequests())->toHaveCount(1)
        ->and($this->fakeModels()->chatRequests()[0]['model'])->toBe('chatter')
        ->and($this->fakeModels()->chatRequests()[0]['messages'])->toBe([['role' => 'user', 'content' => 'Reply with OK']]);

    $check = ProviderCheck::query()->sole();
    expect($check->model_provider_id)->toBe($provider->id)
        ->and($check->provider_model_id)->toBe(ProviderModel::query()->where('name', 'chatter')->value('id'))
        ->and($check->kind)->toBe(ProviderCheck::KIND_TEST)
        ->and($check->succeeded)->toBeTrue()
        ->and($check->message)->toBe($result->message)
        ->and($check->duration_ms)->toBeGreaterThanOrEqual(0);
});

it('embeds one text when the provider only has an embeddings model', function () {
    $provider = testedProvider([['name' => 'embedder', 'embeddings' => true, 'dimensions' => 8]]);

    $result = app(ProviderTester::class)->test($provider);

    expect($result->succeeded)->toBeTrue()
        ->and($result->message)->toBe('Connected. Model "embedder" returned a vector of 8 numbers.')
        ->and($this->fakeModels()->embedRequests())->toHaveCount(1)
        ->and($this->fakeModels()->chatRequests())->toBe([]);
});

it('reports the connection result and that there is no model to try', function () {
    $provider = testedProvider();

    $result = app(ProviderTester::class)->test($provider);

    expect($result->succeeded)->toBeTrue()
        ->and($result->message)->toBe('Connected. There is no model to try.')
        ->and(ProviderCheck::query()->sole()->provider_model_id)->toBeNull();
});

it('reads a refused key as a clear error and records the failed check', function () {
    Http::fake(['tested.example/*' => Http::response(['error' => ['message' => 'Invalid API key']], 401)]);
    $provider = testedProvider([['name' => 'chatter']]);

    $result = testerWithRealDriver()->test($provider);

    expect($result->succeeded)->toBeFalse()
        ->and($result->message)->toBe('The provider refused the API key (HTTP 401).')
        ->and(ProviderCheck::query()->sole()->succeeded)->toBeFalse()
        ->and(ProviderCheck::query()->sole()->message)->toBe('The provider refused the API key (HTTP 401).');
});

it('reports a failing sample call after a good connection', function () {
    $provider = testedProvider([['name' => 'chatter']]);
    $this->fakeModels()->failWith(new ModelTimeout('The model did not answer within 30 seconds.'));

    $result = app(ProviderTester::class)->test($provider);

    expect($result->succeeded)->toBeFalse()
        ->and($result->message)->toBe('Connected. Model "chatter" failed: The model did not answer within 30 seconds.');
});

it('never writes a realm model call for a test', function () {
    $this->fakeModels()->replyWith('OK');

    app(ProviderTester::class)->test(testedProvider([['name' => 'chatter']]));

    expect(ModelCall::query()->count())->toBe(0);
});
