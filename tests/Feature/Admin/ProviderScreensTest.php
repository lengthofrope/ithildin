<?php

use App\ModelProviders\DriverRegistry;
use App\ModelProviders\Drivers\OpenAiCompatibleDriver;
use App\Models\ModelProvider;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->provider = ModelProvider::query()->create([
        'name' => 'Mistral EU',
        'driver' => 'openai_compatible',
        'base_url' => 'https://api.mistral.example/v1',
        'api_key' => 'sk-secret-key-abcd',
        'enabled' => false,
        'data_location' => 'eu',
    ]);
    $this->model = ProviderModel::query()->create([
        'model_provider_id' => $this->provider->id,
        'name' => 'mistral-small',
        'structured_output' => true,
        'tool_calling' => true,
    ]);
});

/**
 * A realm admin who is not a global admin.
 */
function realmAdmin(): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), RealmRole::RealmAdmin);

    return $user;
}

it('refuses every provider route for a realm admin', function (string $method, string $uri) {
    $this->actingAs(realmAdmin())->call($method, str_replace(['{p}', '{m}'], [$this->provider->id, $this->model->id], $uri), ['name' => 'x'])->assertForbidden();
})->with([
    ['GET', '/admin/providers'],
    ['GET', '/admin/providers/create'],
    ['POST', '/admin/providers'],
    ['GET', '/admin/providers/{p}/edit'],
    ['PATCH', '/admin/providers/{p}'],
    ['DELETE', '/admin/providers/{p}'],
    ['POST', '/admin/providers/{p}/enable'],
    ['POST', '/admin/providers/{p}/disable'],
    ['POST', '/admin/providers/{p}/test'],
    ['POST', '/admin/providers/{p}/models'],
    ['PATCH', '/admin/providers/{p}/models/{m}'],
    ['DELETE', '/admin/providers/{p}/models/{m}'],
]);

it('shows Model providers in the admin navigation for global admins only', function () {
    $this->actingAs(realmAdmin())->get('/')->assertDontSee('Model providers');
    $this->actingAs($this->admin)->get('/admin/providers')->assertSee('Model providers');
});

it('lists providers with driver, location, state, models with badges and the last check', function () {
    ProviderCheck::query()->create(['model_provider_id' => $this->provider->id, 'kind' => ProviderCheck::KIND_TEST, 'succeeded' => true, 'message' => 'Connected. Model replied: OK', 'duration_ms' => 12]);

    $this->actingAs($this->admin)->get('/admin/providers')
        ->assertOk()
        ->assertSee('Mistral EU')
        ->assertSee('openai_compatible')
        ->assertSee('eu')
        ->assertSee('mistral-small')
        ->assertSee('Tool calling')
        ->assertSee('Structured output')
        ->assertSee('Connected. Model replied: OK');
});

it('creates a provider and never renders the full key on the edit page', function () {
    $this->actingAs($this->admin)->post('/admin/providers', [
        'name' => 'Claude', 'driver' => 'anthropic', 'base_url' => 'https://api.anthropic.example', 'data_location' => 'us', 'api_key' => 'sk-ant-supersecret-wxyz',
    ])->assertRedirect('/admin/providers');

    $created = ModelProvider::query()->where('name', 'Claude')->firstOrFail();
    $response = $this->actingAs($this->admin)->get("/admin/providers/{$created->id}/edit");

    $response->assertOk()->assertSee('Key saved, ends in ••••wxyz')->assertSee('remove_key', false);
    expect($response->getContent())->not->toContain('sk-ant-supersecret-wxyz');
});

it('keeps the stored key on a blank update and clears it with remove key', function () {
    $this->actingAs($this->admin)->patch("/admin/providers/{$this->provider->id}", [
        'name' => 'Mistral EU 2', 'driver' => 'openai_compatible', 'base_url' => 'https://api.mistral.example/v1', 'data_location' => 'eu', 'api_key' => '',
    ])->assertRedirect('/admin/providers');
    expect($this->provider->fresh()->api_key)->toBe('sk-secret-key-abcd')->and($this->provider->fresh()->name)->toBe('Mistral EU 2');

    $this->actingAs($this->admin)->patch("/admin/providers/{$this->provider->id}", [
        'name' => 'Mistral EU 2', 'driver' => 'openai_compatible', 'base_url' => 'https://api.mistral.example/v1', 'data_location' => 'eu', 'remove_key' => '1',
    ]);
    expect($this->provider->fresh()->api_key)->toBeNull();
});

it('enables and disables a provider', function () {
    $this->actingAs($this->admin)->post("/admin/providers/{$this->provider->id}/enable")->assertRedirect('/admin/providers');
    expect($this->provider->fresh()->enabled)->toBeTrue();

    $this->actingAs($this->admin)->post("/admin/providers/{$this->provider->id}/disable")->assertRedirect('/admin/providers');
    expect($this->provider->fresh()->enabled)->toBeFalse();
});

it('adds, updates and deletes a model', function () {
    $this->actingAs($this->admin)->post("/admin/providers/{$this->provider->id}/models", ['name' => 'mistral-large', 'tool_calling' => '1'])
        ->assertRedirect("/admin/providers/{$this->provider->id}/edit");
    $added = ProviderModel::query()->where('name', 'mistral-large')->firstOrFail();
    expect($added->tool_calling)->toBeTrue();

    $this->actingAs($this->admin)->patch("/admin/providers/{$this->provider->id}/models/{$added->id}", ['name' => 'mistral-large-2']);
    expect($added->fresh()->name)->toBe('mistral-large-2')->and($added->fresh()->tool_calling)->toBeFalse();

    $this->actingAs($this->admin)->delete("/admin/providers/{$this->provider->id}/models/{$added->id}")->assertRedirect();
    expect(ProviderModel::query()->whereKey($added->id)->exists())->toBeFalse();
});

it('shows a validation error for a bad provider form', function () {
    $this->actingAs($this->admin)->from('/admin/providers/create')->post('/admin/providers', ['name' => '', 'driver' => 'nope'])
        ->assertRedirect('/admin/providers/create')
        ->assertSessionHasErrors(['name', 'driver']);
});

it('shows the wrong-key message after testing a provider', function () {
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), ['openai_compatible' => OpenAiCompatibleDriver::class]));
    Http::fake(['api.mistral.example/*' => Http::response(['error' => ['message' => 'Invalid API key']], 401)]);

    $this->actingAs($this->admin)->post("/admin/providers/{$this->provider->id}/test")->assertRedirect('/admin/providers');

    $this->actingAs($this->admin)->get('/admin/providers')->assertSee('The provider refused the API key (HTTP 401).');
});

it('keeps a provider in use, shows the reasons and offers Disable instead', function () {
    $realm = Realm::factory()->create(['name' => 'Music']);
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => 'extraction', 'provider_model_id' => $this->model->id]);

    $response = $this->actingAs($this->admin)->followingRedirects()->delete("/admin/providers/{$this->provider->id}");

    expect(ModelProvider::query()->whereKey($this->provider->id)->exists())->toBeTrue();
    $response->assertSee('Model for the extraction role in realm &quot;Music&quot;.', false)->assertSee('Disable');
});

it('deletes a provider that is not in use', function () {
    $this->actingAs($this->admin)->delete("/admin/providers/{$this->provider->id}")->assertRedirect('/admin/providers');

    expect(ModelProvider::query()->whereKey($this->provider->id)->exists())->toBeFalse();
});

it('never flashes the api key into the old input when validation fails', function () {
    $this->actingAs($this->admin)->from('/admin/providers/create')->post('/admin/providers', [
        'name' => '', 'driver' => 'nope', 'api_key' => 'sk-leaked-on-error-1234',
    ])->assertSessionHasErrors(['name']);

    expect(session()->getOldInput())->not->toHaveKey('api_key')
        ->and(session()->getOldInput('driver'))->toBe('nope');
});

it('shows a model validation error with the model form, not under the provider name', function () {
    $response = $this->actingAs($this->admin)->from("/admin/providers/{$this->provider->id}/edit")->followingRedirects()
        ->post("/admin/providers/{$this->provider->id}/models", ['name' => 'mistral-small']);

    $response->assertSee('model-name-new-error', false)
        ->assertDontSee('provider-name-error', false);
});

/**
 * Whether the provider form in the response has the forwards upstream box checked.
 */
function upstreamChecked(string $html): bool
{
    return preg_match('/<input type="checkbox" name="forwards_upstream" value="1"\s+checked/', $html) === 1;
}

it('keeps an unchecked upstream box unchecked after a failed provider save', function () {
    $this->provider->forceFill(['forwards_upstream' => true])->save();

    $response = $this->actingAs($this->admin)->from("/admin/providers/{$this->provider->id}/edit")->followingRedirects()
        ->patch("/admin/providers/{$this->provider->id}", ['name' => '', 'driver' => 'openai_compatible', 'base_url' => 'https://api.mistral.example/v1', 'data_location' => 'eu', 'forwards_upstream' => '0']);

    expect(upstreamChecked($response->getContent()))->toBeFalse();
});

it('keeps the stored upstream box and provider name after a refused model delete or a failed model save', function () {
    $this->provider->forceFill(['forwards_upstream' => true])->save();
    $realm = Realm::factory()->create();
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => 'extraction', 'provider_model_id' => $this->model->id]);

    $refused = $this->actingAs($this->admin)->followingRedirects()->delete("/admin/providers/{$this->provider->id}/models/{$this->model->id}");
    expect(upstreamChecked($refused->getContent()))->toBeTrue();

    $invalid = $this->actingAs($this->admin)->from("/admin/providers/{$this->provider->id}/edit")->followingRedirects()
        ->post("/admin/providers/{$this->provider->id}/models", ['name' => 'mistral-small']);
    expect(upstreamChecked($invalid->getContent()))->toBeTrue();
    $invalid->assertSee('id="provider-name" name="name" type="text" maxlength="255" value="Mistral EU"', false);
});
