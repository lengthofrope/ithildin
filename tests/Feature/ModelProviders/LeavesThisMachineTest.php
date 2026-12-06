<?php

use App\ModelProviders\LeavesThisMachine;
use App\ModelProviders\ModelRole;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Create an enabled provider with one model that serves every role.
 */
function noticeModel(string $providerName, string $location, bool $forwardsUpstream = false): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => $providerName,
        'driver' => $location === 'local' ? 'ollama' : 'openai_compatible',
        'base_url' => 'https://models.example',
        'enabled' => true,
        'data_location' => $location,
        'forwards_upstream' => $forwardsUpstream,
    ]);

    return ProviderModel::query()->create([
        'model_provider_id' => $provider->id,
        'name' => "{$providerName} model",
        'embeddings' => true,
        'dimensions' => 768,
        'structured_output' => true,
        'tool_calling' => true,
    ]);
}

/**
 * Point the realm's role at the model.
 */
function noticeOverride(Realm $realm, ModelRole $role, ProviderModel $model): void
{
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => $role, 'provider_model_id' => $model->id]);
}

beforeEach(function () {
    $this->notice = app(LeavesThisMachine::class);
    $this->realm = Realm::factory()->create();
});

it('says nothing leaves the machine for the seeded local defaults', function () {
    foreach (ModelRole::cases() as $role) {
        expect($this->notice->forRole(null, $role))->toBe('Nothing.')
            ->and($this->notice->forRole($this->realm, $role))->toBe('Nothing.');
    }
});

it('names the data, provider and location per role for an external realm override', function () {
    $anthropic = noticeModel('Claude', 'us');

    foreach (ModelRole::cases() as $role) {
        noticeOverride($this->realm, $role, $anthropic);
    }

    expect($this->notice->forRole($this->realm, ModelRole::Embeddings))->toBe('Note text and questions go to Claude in the US.')
        ->and($this->notice->forRole($this->realm, ModelRole::Extraction))->toBe('Note text and candidate names go to Claude in the US.')
        ->and($this->notice->forRole($this->realm, ModelRole::Query))->toBe('Questions, facts and note excerpts from tools go to Claude in the US.')
        ->and($this->notice->forRole(null, ModelRole::Query))->toBe('Nothing.');
});

it('describes the default when no realm is given', function () {
    DB::table('model_role_defaults')->where('role', 'query')->update(['provider_model_id' => noticeModel('Mistral', 'eu')->id]);

    expect($this->notice->forRole(null, ModelRole::Query))->toBe('Questions, facts and note excerpts from tools go to Mistral in the EU.')
        ->and($this->notice->forRole($this->realm, ModelRole::Query))->toBe('Questions, facts and note excerpts from tools go to Mistral in the EU.');
});

it('adds the upstream forwarding for a router', function () {
    noticeOverride($this->realm, ModelRole::Query, noticeModel('Router EU', 'eu', forwardsUpstream: true));

    expect($this->notice->forRole($this->realm, ModelRole::Query))->toBe(
        'Questions, facts and note excerpts from tools go to Router EU in the EU. '
        .'Router EU forwards each request to an upstream model host, whose data policy applies.'
    );
});

it('says nothing leaves a local-only realm whose external override is skipped', function () {
    DB::table('realms')->where('id', $this->realm->id)->update(['local_models_only' => true]);
    noticeOverride($this->realm, ModelRole::Query, noticeModel('Claude', 'us'));

    expect($this->notice->forRole($this->realm->refresh(), ModelRole::Query))->toBe('Nothing.');
});

it('says nothing leaves when the factory would refuse or find no model', function () {
    DB::table('realms')->where('id', $this->realm->id)->update(['local_models_only' => true]);
    DB::table('model_role_defaults')->where('role', 'query')->update(['provider_model_id' => noticeModel('Claude', 'us')->id]);
    DB::table('model_role_defaults')->where('role', 'extraction')->delete();

    expect($this->notice->forRole($this->realm->refresh(), ModelRole::Query))->toBe('Nothing.')
        ->and($this->notice->forRole(null, ModelRole::Extraction))->toBe('Nothing.');
});

it('ignores a disabled external override like the factory does', function () {
    $claude = noticeModel('Claude', 'us');
    $claude->provider->update(['enabled' => false]);
    noticeOverride($this->realm, ModelRole::Query, $claude);

    expect($this->notice->forRole($this->realm, ModelRole::Query))->toBe('Nothing.');
});

it('names what an import suggestion sends and where for an external extraction model', function () {
    noticeOverride($this->realm, ModelRole::Extraction, noticeModel('Router EU', 'eu', forwardsUpstream: true));

    expect($this->notice->forImportSuggestion($this->realm))->toBe(
        'Column headers, up to 10 sample rows and candidate node names go to Router EU in the EU. '
        .'Router EU forwards each request to an upstream model host, whose data policy applies.'
    );
});

it('says an import suggestion sends nothing for a local model or a local-only realm', function () {
    expect($this->notice->forImportSuggestion($this->realm))->toBe('Nothing.');

    DB::table('realms')->where('id', $this->realm->id)->update(['local_models_only' => true]);
    noticeOverride($this->realm, ModelRole::Extraction, noticeModel('Claude', 'us'));

    expect($this->notice->forImportSuggestion($this->realm->refresh()))->toBe('Nothing.');
});
