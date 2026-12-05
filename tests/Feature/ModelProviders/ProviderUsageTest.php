<?php

use App\ModelProviders\ProviderAdministration;
use App\ModelProviders\ProviderChangeRefused;
use App\ModelProviders\ProviderUsage;
use App\Models\ModelProvider;
use App\Models\Note;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Create an enabled, unused provider with one chat model.
 */
function unusedProvider(): ModelProvider
{
    $provider = ModelProvider::query()->create([
        'name' => 'Unused provider',
        'driver' => 'openai_compatible',
        'base_url' => 'https://unused.example/v1',
        'enabled' => true,
        'data_location' => 'eu',
    ]);

    ProviderModel::query()->create([
        'model_provider_id' => $provider->id,
        'name' => 'unused-chat',
        'structured_output' => true,
        'tool_calling' => true,
    ]);

    return $provider;
}

beforeEach(function () {
    $this->usage = app(ProviderUsage::class);
    $this->provider = unusedProvider();
    $this->model = $this->provider->models()->sole();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
    $this->admin = User::factory()->globalAdmin()->create();
});

it('has no reasons for a provider that was never used', function () {
    expect($this->usage->reasons($this->provider))->toBe([]);
});

it('names the role a provider model is the default for', function () {
    DB::table('model_role_defaults')->where('role', 'query')->update(['provider_model_id' => $this->model->id]);

    expect($this->usage->reasons($this->provider))->toBe(['Default model for the query role.']);
});

it('names the realm and role of a realm setting', function () {
    DB::table('realm_model_settings')->insert([
        'realm_id' => $this->realm->id,
        'role' => 'extraction',
        'provider_model_id' => $this->model->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($this->usage->reasons($this->provider))->toBe(['Model for the extraction role in realm "Music".']);
});

it('counts logged model calls', function () {
    DB::table('model_calls')->insert(array_fill(0, 2, [
        'realm_id' => $this->realm->id,
        'role' => 'query',
        'operation' => 'chat',
        'model_provider_id' => $this->provider->id,
        'provider_model_id' => $this->model->id,
        'duration_ms' => 10,
        'succeeded' => true,
    ]));

    expect($this->usage->reasons($this->provider))->toBe(['2 logged model calls.']);
});

it('counts embedded notes', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id]);
    DB::table('note_embeddings')->updateOrInsert(['note_id' => $note->id], [
        'realm_id' => $this->realm->id,
        'status' => 'embedded',
        'provider_model_id' => $this->model->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($this->usage->reasons($this->provider))->toBe(['1 note embedded with its models.']);
});

it('counts eval runs that used one of its models', function () {
    DB::table('eval_runs')->insert([
        'realm_id' => $this->realm->id,
        'embedding_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'query_model_id' => $this->model->id,
        'k' => 5,
        'min_similarity' => 0.3,
        'started_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($this->usage->reasons($this->provider))->toBe(['1 eval run.']);
});

it('lists the reasons of one model only for that model', function () {
    $other = ProviderModel::query()->create(['model_provider_id' => $this->provider->id, 'name' => 'other-chat']);
    DB::table('model_role_defaults')->where('role', 'query')->update(['provider_model_id' => $this->model->id]);

    expect($this->usage->modelReasons($this->model))->toBe(['Default model for the query role.'])
        ->and($this->usage->modelReasons($other))->toBe([]);
});

it('refuses to delete a provider in use and names why', function () {
    DB::table('model_role_defaults')->where('role', 'query')->update(['provider_model_id' => $this->model->id]);

    expect(fn () => app(ProviderAdministration::class)->delete($this->admin, $this->provider))
        ->toThrow(ProviderChangeRefused::class, 'Default model for the query role.');

    expect(ModelProvider::query()->whereKey($this->provider->id)->exists())->toBeTrue();
});

it('deletes an unused provider with its models and checks', function () {
    ProviderCheck::query()->create([
        'model_provider_id' => $this->provider->id,
        'provider_model_id' => $this->model->id,
        'kind' => ProviderCheck::KIND_TEST,
        'succeeded' => true,
        'duration_ms' => 12,
    ]);

    app(ProviderAdministration::class)->delete($this->admin, $this->provider);

    expect(ModelProvider::query()->whereKey($this->provider->id)->exists())->toBeFalse()
        ->and(ProviderModel::query()->whereKey($this->model->id)->exists())->toBeFalse()
        ->and(ProviderCheck::query()->where('model_provider_id', $this->provider->id)->exists())->toBeFalse();
});

/**
 * Write an embedding switch of the given status in the realm towards the model.
 */
function usageSwitch(Realm $realm, ProviderModel $model, string $status): void
{
    DB::table('embedding_switches')->insert([
        'realm_id' => $realm->id,
        'from_provider_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'to_provider_model_id' => $model->id,
        'status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('blocks deleting a model and its provider while a queued switch targets the model', function () {
    $this->model->update(['embeddings' => true, 'dimensions' => 16]);
    usageSwitch($this->realm, $this->model, 'queued');

    expect($this->usage->modelReasons($this->model))->toBe(['Open embedding switch in realm "Music".'])
        ->and($this->usage->reasons($this->provider))->toBe(['Open embedding switch in realm "Music".']);

    expect(fn () => app(ProviderAdministration::class)->deleteModel($this->admin, $this->model))
        ->toThrow(ProviderChangeRefused::class, 'Open embedding switch in realm "Music".');
    expect(fn () => app(ProviderAdministration::class)->delete($this->admin, $this->provider))
        ->toThrow(ProviderChangeRefused::class, 'Open embedding switch in realm "Music".');
});

it('names a running switch that moves away from the model', function () {
    $other = Realm::factory()->create(['name' => 'Films']);
    DB::table('embedding_switches')->insert([
        'realm_id' => $other->id,
        'from_provider_model_id' => $this->model->id,
        'to_provider_model_id' => ProviderModel::query()->where('embeddings', true)->value('id'),
        'status' => 'running',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect($this->usage->modelReasons($this->model))->toBe(['Open embedding switch in realm "Films".']);
});

it('does not count a finished or failed switch as use', function () {
    usageSwitch($this->realm, $this->model, 'done');
    usageSwitch($this->realm, $this->model, 'failed');

    expect($this->usage->reasons($this->provider))->toBe([]);
});
