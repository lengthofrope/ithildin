<?php

use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\DriverRegistry;
use App\ModelProviders\EmbeddingSwitchStatus;
use App\ModelProviders\ModelRole;
use App\Models\EmbeddingSwitch;
use App\Models\ModelCall;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
});

/**
 * An enabled provider at the location with one model that has the given capability flags.
 *
 * @param  array<string, mixed>  $flags
 */
function screenModel(string $name, string $location = 'local', array $flags = ['structured_output' => true, 'tool_calling' => true], bool $forwards = false): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => "Screen {$name}",
        'driver' => $location === 'local' ? 'ollama' : 'openai_compatible',
        'base_url' => "https://{$name}.example",
        'enabled' => true,
        'data_location' => $location,
        'forwards_upstream' => $forwards,
    ]);

    return ProviderModel::query()->create(['model_provider_id' => $provider->id, 'name' => $name, ...$flags]);
}

it('refuses every model settings route for a realm admin', function (string $method, string $uri) {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $this->realm, RealmRole::RealmAdmin);

    $this->actingAs($user)->call($method, str_replace('{r}', (string) $this->realm->id, $uri), ['model_id' => 1])->assertForbidden();
})->with([
    ['GET', '/admin/models'],
    ['PATCH', '/admin/models/roles/query'],
    ['PATCH', '/admin/models/realms/{r}/local-only'],
    ['POST', '/admin/models/tokens-per-second'],
    ['POST', '/admin/models/switches/1/retry'],
]);

it('links the Model providers navigation item here and the page links the providers page', function () {
    $this->actingAs($this->admin)->get('/admin/models')
        ->assertOk()
        ->assertSee('href="'.route('admin.models.show').'"', false)
        ->assertSee('href="'.route('admin.providers.index').'"', false);
});

it('shows a tab for the defaults and one per realm', function () {
    $this->actingAs($this->admin)->get('/admin/models')
        ->assertSee('Defaults')
        ->assertSee('Music')
        ->assertSee('scope='.$this->realm->id, false);
});

it('offers only capable enabled models, only local ones for a local-only realm', function () {
    $local = screenModel('local-chat');
    $external = screenModel('cloud-chat', 'eu');
    $plain = screenModel('plain-model', 'local', []);
    $this->realm->forceFill(['local_models_only' => true])->save();

    $html = $this->actingAs($this->admin)->get("/admin/models?scope={$this->realm->id}")->getContent();

    expect($html)->toContain('local-chat')->and($html)->not->toContain('cloud-chat')->and($html)->not->toContain('plain-model');

    $defaults = $this->actingAs($this->admin)->get('/admin/models')->getContent();
    expect($defaults)->toContain('cloud-chat')->and($defaults)->not->toContain('plain-model');
});

it('shows the leaves-this-machine notice per role for a local and an OpenRouter model', function () {
    $this->actingAs($this->admin)->get('/admin/models')->assertSee('Nothing.');

    $openRouter = screenModel('router-chat', 'eu', ['structured_output' => true, 'tool_calling' => true], forwards: true);
    ModelRoleDefault::query()->where('role', ModelRole::Query)->update(['provider_model_id' => $openRouter->id]);

    $this->actingAs($this->admin)->get('/admin/models')
        ->assertSee('Questions, facts and note excerpts from tools go to Screen router-chat in the EU.')
        ->assertSee('Screen router-chat forwards each request to an upstream model host, whose data policy applies.');
});

it('sets the default model of a role', function () {
    $model = screenModel('new-query');

    $this->actingAs($this->admin)->patch('/admin/models/roles/query', ['scope' => 'defaults', 'model_id' => $model->id])
        ->assertRedirect(route('admin.models.show', ['scope' => 'defaults']));

    expect(ModelRoleDefault::query()->where('role', ModelRole::Query)->value('provider_model_id'))->toBe($model->id);
});

it('sets a realm override and clears it with use defaults', function () {
    $model = screenModel('realm-query');

    $this->actingAs($this->admin)->patch('/admin/models/roles/query', ['scope' => (string) $this->realm->id, 'model_id' => $model->id]);
    expect(RealmModelSetting::query()->where('realm_id', $this->realm->id)->where('role', ModelRole::Query)->value('provider_model_id'))->toBe($model->id);

    $this->actingAs($this->admin)->patch('/admin/models/roles/query', ['scope' => (string) $this->realm->id, 'model_id' => '']);
    expect(RealmModelSetting::query()->where('realm_id', $this->realm->id)->exists())->toBeFalse();
});

it('shows the refusal for a model without the role capability', function () {
    $plain = screenModel('no-tools', 'local', ['structured_output' => true]);

    $this->actingAs($this->admin)->patch('/admin/models/roles/query', ['scope' => 'defaults', 'model_id' => $plain->id])
        ->assertRedirect()
        ->assertSessionHasErrors(['model']);

    expect(session('errors')->first('model'))->toContain('no tool_calling');
    expect(ModelRoleDefault::query()->where('role', ModelRole::Query)->value('provider_model_id'))->not->toBe($plain->id);
});

it('shows the refusal for an external model in a local-only realm', function () {
    $external = screenModel('cloud-chat', 'eu');
    $this->realm->forceFill(['local_models_only' => true])->save();

    $this->actingAs($this->admin)->patch('/admin/models/roles/query', ['scope' => (string) $this->realm->id, 'model_id' => $external->id])
        ->assertSessionHasErrors(['model']);

    expect(session('errors')->first('model'))->toContain('only allows local models');
    expect(RealmModelSetting::query()->where('realm_id', $this->realm->id)->exists())->toBeFalse();
});

it('toggles local-only and refuses it while a role uses an external model', function () {
    $this->actingAs($this->admin)->patch("/admin/models/realms/{$this->realm->id}/local-only", ['local_only' => '1'])->assertRedirect();
    expect($this->realm->fresh()->local_models_only)->toBeTrue();

    $this->actingAs($this->admin)->patch("/admin/models/realms/{$this->realm->id}/local-only", ['local_only' => '0']);
    expect($this->realm->fresh()->local_models_only)->toBeFalse();

    $external = screenModel('cloud-chat', 'eu');
    RealmModelSetting::query()->create(['realm_id' => $this->realm->id, 'role' => ModelRole::Query, 'provider_model_id' => $external->id]);

    $this->actingAs($this->admin)->patch("/admin/models/realms/{$this->realm->id}/local-only", ['local_only' => '1'])->assertSessionHasErrors(['local_only']);
    expect($this->realm->fresh()->local_models_only)->toBeFalse();
});

it('warns on the embeddings card that switching re-embeds the notes', function () {
    $this->actingAs($this->admin)->get("/admin/models?scope={$this->realm->id}")
        ->assertSee('re-embeds all notes of this realm');
});

it('starts an embedding switch and shows its progress', function () {
    Queue::fake();
    $target = screenModel('other-embed', 'local', ['embeddings' => true, 'dimensions' => 8]);

    $this->actingAs($this->admin)->patch('/admin/models/roles/embeddings', ['scope' => (string) $this->realm->id, 'model_id' => $target->id])
        ->assertSessionHasNoErrors();

    $switch = EmbeddingSwitch::query()->where('realm_id', $this->realm->id)->sole();
    $switch->update(['status' => EmbeddingSwitchStatus::Running, 'total' => 20, 'embedded' => 5]);

    $this->actingAs($this->admin)->get("/admin/models?scope={$this->realm->id}")
        ->assertSee('5 of 20')
        ->assertSee('other-embed');
});

it('shows a retry button for a failed switch and retries it', function () {
    Queue::fake();
    $target = screenModel('other-embed', 'local', ['embeddings' => true, 'dimensions' => 8]);
    $switch = EmbeddingSwitch::query()->create([
        'realm_id' => $this->realm->id,
        'to_provider_model_id' => $target->id,
        'status' => EmbeddingSwitchStatus::Failed,
        'error' => 'Two notes failed',
        'total' => 10,
        'embedded' => 8,
        'failed' => 2,
    ]);

    $this->actingAs($this->admin)->get("/admin/models?scope={$this->realm->id}")
        ->assertSee('Two notes failed')
        ->assertSee(route('admin.models.retry-switch', $switch), false);

    $this->actingAs($this->admin)->post(route('admin.models.retry-switch', $switch))->assertSessionHasNoErrors();
    expect($switch->fresh()->status)->toBe(EmbeddingSwitchStatus::Queued);
});

it('shows the Ollama base URL and the last tokens per second result', function () {
    ProviderCheck::query()->create([
        'model_provider_id' => ModelProvider::query()->where('driver', 'ollama')->value('id'),
        'kind' => ProviderCheck::KIND_TOKENS_PER_SECOND,
        'succeeded' => true,
        'message' => '42.0 tokens per second on "qwen".',
        'duration_ms' => 100,
        'tokens_per_second' => 42.0,
    ]);

    $this->actingAs($this->admin)->get('/admin/models')
        ->assertSee(ModelProvider::query()->where('driver', 'ollama')->value('base_url'))
        ->assertSee('Measure tokens per second')
        ->assertSee('42.0 tokens per second on "qwen".');
});

it('measures tokens per second and records the check', function () {
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), ['ollama' => OllamaDriver::class]));
    Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Hi'], 'eval_count' => 100, 'eval_duration' => 2_000_000_000])]);

    $this->actingAs($this->admin)->post('/admin/models/tokens-per-second')->assertRedirect()->assertSessionHasNoErrors();

    expect(ProviderCheck::query()->where('kind', ProviderCheck::KIND_TOKENS_PER_SECOND)->latest('id')->first()->tokens_per_second)->toBe(50.0);
});

it('shows the refusal when the query model is not a local Ollama model', function () {
    $external = screenModel('cloud-chat', 'eu');
    ModelRoleDefault::query()->where('role', ModelRole::Query)->update(['provider_model_id' => $external->id]);

    $this->actingAs($this->admin)->post('/admin/models/tokens-per-second')->assertSessionHasErrors(['tokens_per_second']);
});

it('lists the last 50 model calls with realm, role, provider, model, duration and failures', function () {
    $model = ProviderModel::query()->where('embeddings', true)->firstOrFail();
    foreach (range(1, 52) as $i) {
        ModelCall::query()->create([
            'realm_id' => $this->realm->id,
            'role' => ModelRole::Embeddings,
            'operation' => 'embed',
            'model_provider_id' => $model->model_provider_id,
            'provider_model_id' => $model->id,
            'duration_ms' => 1000 + $i,
            'succeeded' => $i !== 52,
            'error_message' => $i === 52 ? 'Timed out' : null,
        ]);
    }

    $response = $this->actingAs($this->admin)->get('/admin/models');

    $response->assertSee('Recent calls')->assertSee('Music')->assertSee($model->name)->assertSee('Failed')->assertSee('1052');
    expect(substr_count($response->getContent(), 'data-call-row'))->toBe(50);
});

it('shows an empty state without calls', function () {
    $this->actingAs($this->admin)->get('/admin/models')->assertSee('No model calls yet');
});

it('refuses a role change for a realm scope that no longer exists instead of changing the default', function () {
    $model = screenModel('stale-query');
    $default = ModelRoleDefault::query()->where('role', ModelRole::Query)->value('provider_model_id');

    $this->actingAs($this->admin)->patch('/admin/models/roles/query', ['scope' => '999999', 'model_id' => $model->id])->assertNotFound();

    expect(ModelRoleDefault::query()->where('role', ModelRole::Query)->value('provider_model_id'))->toBe($default);
});

it('refuses a model id that no longer exists instead of clearing the realm override', function () {
    $model = screenModel('realm-query');
    RealmModelSetting::query()->create(['realm_id' => $this->realm->id, 'role' => ModelRole::Query, 'provider_model_id' => $model->id]);

    $this->actingAs($this->admin)->patch('/admin/models/roles/query', ['scope' => (string) $this->realm->id, 'model_id' => '999999'])->assertNotFound();

    expect(RealmModelSetting::query()->where('realm_id', $this->realm->id)->value('provider_model_id'))->toBe($model->id);
});

it('never shows the provider response body of a failed call, which can echo note text or a key', function () {
    $model = ProviderModel::query()->where('embeddings', true)->firstOrFail();
    ModelCall::query()->create([
        'realm_id' => $this->realm->id,
        'role' => ModelRole::Embeddings,
        'operation' => 'embed',
        'model_provider_id' => $model->model_provider_id,
        'provider_model_id' => $model->id,
        'duration_ms' => 12,
        'succeeded' => false,
        'error_class' => App\ModelProviders\Exceptions\ModelHttpError::class,
        'error_message' => 'Model provider answered HTTP 400. {"error":"input too long: Secret diary entry about Anna","key":"sk-or-v1-abcd"}',
    ]);

    $this->actingAs($this->admin)->get('/admin/models')
        ->assertSee('Failed')
        ->assertSee('ModelHttpError')
        ->assertDontSee('Secret diary entry')
        ->assertDontSee('sk-or-v1-abcd');
});

it('shows the Ollama provider of the default query model, which the measurement times', function () {
    $second = screenModel('gpu-box-query');
    ModelRoleDefault::query()->where('role', ModelRole::Query)->update(['provider_model_id' => $second->id]);
    ProviderCheck::query()->create([
        'model_provider_id' => $second->model_provider_id,
        'kind' => ProviderCheck::KIND_TOKENS_PER_SECOND,
        'succeeded' => true,
        'message' => '77.0 tokens per second on "gpu-box-query".',
        'duration_ms' => 100,
        'tokens_per_second' => 77.0,
    ]);

    $this->actingAs($this->admin)->get('/admin/models')
        ->assertSee($second->provider->base_url)
        ->assertSee('77.0 tokens per second on "gpu-box-query".');
});
