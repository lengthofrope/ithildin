<?php

use App\ModelProviders\EmbeddingSwitchStatus;
use App\ModelProviders\ModelRole;
use App\ModelProviders\ModelSettings;
use App\ModelProviders\SwitchRealmEmbeddings;
use App\Models\EmbeddingSwitch;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * Create an enabled provider at the location with one embeddings model.
 */
function defaultSwitchModel(string $name, string $location = 'local'): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => "Default switch provider {$name}",
        'driver' => $location === 'local' ? 'ollama' : 'openai_compatible',
        'base_url' => "https://{$name}.example",
        'enabled' => true,
        'data_location' => $location,
    ]);

    return ProviderModel::query()->create([
        'model_provider_id' => $provider->id,
        'name' => $name,
        'embeddings' => true,
        'dimensions' => 16,
    ]);
}

/**
 * The realm's embeddings override model id, null without one.
 */
function defaultSwitchPin(Realm $realm): ?int
{
    return RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', ModelRole::Embeddings)->value('provider_model_id');
}

beforeEach(function () {
    Queue::fake();
    $this->settings = app(ModelSettings::class);
    $this->admin = User::factory()->globalAdmin()->create();
    $this->old = ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->sole()->providerModel;
});

it('pins the old model on every inheriting realm and starts one switch per realm', function () {
    [$music, $films] = Realm::factory()->count(2)->create();
    $own = Realm::factory()->create();
    $ownModel = defaultSwitchModel('own-embed');
    RealmModelSetting::query()->create(['realm_id' => $own->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => $ownModel->id]);
    $new = defaultSwitchModel('bge-m3');

    $this->settings->setDefault($this->admin, ModelRole::Embeddings, $new);

    expect(ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->value('provider_model_id'))->toBe($new->id)
        ->and(defaultSwitchPin($music))->toBe($this->old->id)
        ->and(defaultSwitchPin($films))->toBe($this->old->id)
        ->and(defaultSwitchPin($own))->toBe($ownModel->id);

    $switches = EmbeddingSwitch::query()->orderBy('realm_id')->get();
    expect($switches->pluck('realm_id')->all())->toBe([$music->id, $films->id])
        ->and($switches->pluck('from_provider_model_id')->unique()->all())->toBe([$this->old->id])
        ->and($switches->pluck('to_provider_model_id')->unique()->all())->toBe([$new->id])
        ->and($switches->every(fn (EmbeddingSwitch $switch) => $switch->status === EmbeddingSwitchStatus::Queued))->toBeTrue();
    Queue::assertPushed(SwitchRealmEmbeddings::class, 2);
});

it('keeps the local pin of a local-only realm and starts no switch when the new default is external', function () {
    $local = Realm::factory()->create();
    $local->forceFill(['local_models_only' => true])->save();
    $open = Realm::factory()->create();
    $new = defaultSwitchModel('remote-embed', 'eu');

    $this->settings->setDefault($this->admin, ModelRole::Embeddings, $new);

    expect(defaultSwitchPin($local))->toBe($this->old->id)
        ->and(EmbeddingSwitch::query()->where('realm_id', $local->id)->exists())->toBeFalse()
        ->and(EmbeddingSwitch::query()->where('realm_id', $open->id)->value('to_provider_model_id'))->toBe($new->id);
});

it('switches a local-only realm when the new default is local', function () {
    $local = Realm::factory()->create();
    $local->forceFill(['local_models_only' => true])->save();
    $new = defaultSwitchModel('bge-m3');

    $this->settings->setDefault($this->admin, ModelRole::Embeddings, $new);

    expect(EmbeddingSwitch::query()->where('realm_id', $local->id)->value('to_provider_model_id'))->toBe($new->id);
});

it('pins a realm that is already switching without starting a second switch', function () {
    $realm = Realm::factory()->create();
    $this->settings->setForRealm($this->admin, $realm, ModelRole::Embeddings, defaultSwitchModel('mxbai'));
    $new = defaultSwitchModel('bge-m3');

    $this->settings->setDefault($this->admin, ModelRole::Embeddings, $new);

    expect(defaultSwitchPin($realm))->toBe($this->old->id)
        ->and(EmbeddingSwitch::query()->where('realm_id', $realm->id)->count())->toBe(1);
});

it('changes nothing when the default is set to the current default', function () {
    $realm = Realm::factory()->create();

    $this->settings->setDefault($this->admin, ModelRole::Embeddings, $this->old);

    expect(defaultSwitchPin($realm))->toBeNull()
        ->and(EmbeddingSwitch::query()->exists())->toBeFalse();
});

it('moves the default for a local-only realm that could not use the external old default', function () {
    $external = defaultSwitchModel('remote-embed', 'eu');
    ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->update(['provider_model_id' => $external->id]);
    $local = Realm::factory()->create();
    $local->forceFill(['local_models_only' => true])->save();
    $new = defaultSwitchModel('bge-m3');

    $this->settings->setDefault($this->admin, ModelRole::Embeddings, $new);

    expect(ModelRoleDefault::query()->where('role', ModelRole::Embeddings)->value('provider_model_id'))->toBe($new->id)
        ->and(defaultSwitchPin($local))->toBeNull();
});
