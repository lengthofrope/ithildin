<?php

use App\ModelProviders\Exceptions\ModelSettingRefused;
use App\ModelProviders\ModelRole;
use App\ModelProviders\ModelSettings;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Create an enabled provider at the location with one model carrying the given capability flags.
 *
 * @param  array<string, mixed>  $flags
 */
function settingsModel(string $name, string $location = 'local', array $flags = [], bool $enabled = true): ProviderModel
{
    $provider = ModelProvider::query()->create([
        'name' => "Settings provider {$name}",
        'driver' => $location === 'local' ? 'ollama' : 'openai_compatible',
        'base_url' => "https://{$name}.example",
        'enabled' => $enabled,
        'data_location' => $location,
    ]);

    return ProviderModel::query()->create([
        'model_provider_id' => $provider->id,
        'name' => $name,
        ...$flags,
    ]);
}

/**
 * A model that can serve the query and extraction roles.
 */
function settingsChatModel(string $name, string $location = 'local', bool $enabled = true): ProviderModel
{
    return settingsModel($name, $location, ['structured_output' => true, 'tool_calling' => true], $enabled);
}

/**
 * The model id that serves the role by default.
 */
function settingsDefaultId(ModelRole $role): int
{
    return ModelRoleDefault::query()->where('role', $role)->sole()->provider_model_id;
}

/**
 * The model id of the realm's override for the role, null without one.
 */
function settingsOverrideId(Realm $realm, ModelRole $role): ?int
{
    return RealmModelSetting::query()->where('realm_id', $realm->id)->where('role', $role)->value('provider_model_id');
}

beforeEach(function () {
    $this->settings = app(ModelSettings::class);
    $this->admin = User::factory()->globalAdmin()->create();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
});

it('lets only global admins change the defaults, realm models and local-only flag', function () {
    $user = User::factory()->create();
    $model = settingsChatModel('qwen-big');

    expect(fn () => $this->settings->setDefault($user, ModelRole::Query, $model))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->settings->setForRealm($user, $this->realm, ModelRole::Query, $model))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->settings->setLocalOnly($user, $this->realm, true))->toThrow(AuthorizationException::class);

    expect(settingsDefaultId(ModelRole::Query))->not->toBe($model->id)
        ->and(settingsOverrideId($this->realm, ModelRole::Query))->toBeNull();
});

it('writes a query or extraction default at once', function () {
    $model = settingsChatModel('qwen-big');

    $this->settings->setDefault($this->admin, ModelRole::Query, $model);
    $this->settings->setDefault($this->admin, ModelRole::Extraction, $model);

    expect(settingsDefaultId(ModelRole::Query))->toBe($model->id)
        ->and(settingsDefaultId(ModelRole::Extraction))->toBe($model->id);
});

it('writes and clears a realm override for the query role', function () {
    $model = settingsChatModel('qwen-big');

    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, $model);
    expect(settingsOverrideId($this->realm, ModelRole::Query))->toBe($model->id);

    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, null);
    expect(settingsOverrideId($this->realm, ModelRole::Query))->toBeNull();
});

it('refuses a model without the capability of the role', function (ModelRole $role, array $flags, string $capability) {
    $model = settingsModel('lacking', 'local', $flags);
    $before = settingsDefaultId($role);

    expect(fn () => $this->settings->setDefault($this->admin, $role, $model))
        ->toThrow(ModelSettingRefused::class, "Model \"lacking\" cannot serve the {$role->value} role: it has no {$capability}.")
        ->and(fn () => $this->settings->setForRealm($this->admin, $this->realm, $role, $model))
        ->toThrow(ModelSettingRefused::class, "no {$capability}");

    expect(settingsDefaultId($role))->toBe($before)
        ->and(settingsOverrideId($this->realm, $role))->toBeNull();
})->with([
    'query without tool calling' => [ModelRole::Query, ['structured_output' => true], 'tool_calling'],
    'extraction without structured output' => [ModelRole::Extraction, ['tool_calling' => true], 'structured_output'],
    'embeddings without embeddings' => [ModelRole::Embeddings, ['structured_output' => true, 'tool_calling' => true], 'embeddings'],
]);

it('refuses a model of a disabled provider', function () {
    $model = settingsChatModel('sleeping', 'local', enabled: false);

    expect(fn () => $this->settings->setDefault($this->admin, ModelRole::Query, $model))
        ->toThrow(ModelSettingRefused::class, 'Model "sleeping" belongs to the disabled provider "Settings provider sleeping".')
        ->and(fn () => $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Extraction, $model))
        ->toThrow(ModelSettingRefused::class, 'disabled provider');
});

it('refuses an eu or us model for a local-only realm', function (string $location) {
    $this->realm->forceFill(['local_models_only' => true])->save();
    $model = settingsChatModel("remote-{$location}", $location);

    expect(fn () => $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, $model))
        ->toThrow(ModelSettingRefused::class, "Realm \"Music\" only allows local models, but \"remote-{$location}\" sends data to {$location}.");

    expect(settingsOverrideId($this->realm, ModelRole::Query))->toBeNull();
})->with(['eu', 'us']);

it('refuses an external model for a realm made local-only straight in the database', function () {
    Illuminate\Support\Facades\DB::table('realms')->where('id', $this->realm->id)->update(['local_models_only' => true]);

    expect(fn () => $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, settingsChatModel('remote', 'eu')))
        ->toThrow(ModelSettingRefused::class, 'only allows local models');
});

it('accepts a local model for a local-only realm', function () {
    $this->realm->forceFill(['local_models_only' => true])->save();
    $model = settingsChatModel('local-chat');

    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Extraction, $model);

    expect(settingsOverrideId($this->realm, ModelRole::Extraction))->toBe($model->id);
});

it('switches local-only on and off for a realm on local models', function () {
    $this->settings->setLocalOnly($this->admin, $this->realm, true);
    expect($this->realm->fresh()->local_models_only)->toBeTrue();

    $this->settings->setLocalOnly($this->admin, $this->realm, false);
    expect($this->realm->fresh()->local_models_only)->toBeFalse();
});

it('refuses local-only while the realm has external overrides, naming the roles', function () {
    $remote = settingsChatModel('remote', 'eu');
    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, $remote);
    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Extraction, $remote);

    expect(fn () => $this->settings->setLocalOnly($this->admin, $this->realm, true))
        ->toThrow(ModelSettingRefused::class, 'Realm "Music" cannot allow only local models while these roles use an external model: query, extraction.');

    expect($this->realm->fresh()->local_models_only)->toBeFalse();
});

it('refuses local-only while an external override sits on a disabled provider', function () {
    $remote = settingsChatModel('remote', 'us');
    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, $remote);
    $remote->provider->update(['enabled' => false]);

    expect(fn () => $this->settings->setLocalOnly($this->admin, $this->realm, true))
        ->toThrow(ModelSettingRefused::class, 'external model: query.');
});

it('refuses local-only while the realm inherits an external default, naming the role', function () {
    $this->settings->setDefault($this->admin, ModelRole::Extraction, settingsChatModel('remote', 'eu'));

    expect(fn () => $this->settings->setLocalOnly($this->admin, $this->realm, true))
        ->toThrow(ModelSettingRefused::class, 'external model: extraction.');
});

it('allows local-only when a local override covers an external default', function () {
    $this->settings->setDefault($this->admin, ModelRole::Extraction, settingsChatModel('remote', 'eu'));
    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Extraction, settingsChatModel('local-chat'));

    $this->settings->setLocalOnly($this->admin, $this->realm, true);

    expect($this->realm->fresh()->local_models_only)->toBeTrue();
});

/**
 * A local model that can make embeddings.
 */
function settingsEmbeddingsModel(string $name, string $location = 'local'): ProviderModel
{
    return settingsModel($name, $location, ['embeddings' => true, 'dimensions' => 16]);
}

it('starts an embedding switch for a realm instead of writing the setting', function () {
    Illuminate\Support\Facades\Queue::fake();
    $target = settingsEmbeddingsModel('bge-m3');

    $switch = $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, $target);

    expect($switch)->toBeInstanceOf(App\Models\EmbeddingSwitch::class)
        ->and($switch->realm_id)->toBe($this->realm->id)
        ->and($switch->from_provider_model_id)->toBe(settingsDefaultId(ModelRole::Embeddings))
        ->and($switch->to_provider_model_id)->toBe($target->id)
        ->and($switch->actor_id)->toBe($this->admin->id)
        ->and(settingsOverrideId($this->realm, ModelRole::Embeddings))->toBeNull();
    Illuminate\Support\Facades\Queue::assertPushed(App\ModelProviders\SwitchRealmEmbeddings::class);
});

it('writes query and extraction realm settings at once without a switch', function () {
    Illuminate\Support\Facades\Queue::fake();

    $result = $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, settingsChatModel('qwen-big'));

    expect($result)->toBeNull()
        ->and(App\Models\EmbeddingSwitch::query()->exists())->toBeFalse();
    Illuminate\Support\Facades\Queue::assertNothingPushed();
});

it('switches back to the default when an embeddings override is cleared', function () {
    Illuminate\Support\Facades\Queue::fake();
    $pinned = settingsEmbeddingsModel('bge-m3');
    RealmModelSetting::query()->create(['realm_id' => $this->realm->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => $pinned->id]);

    $switch = $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, null);

    expect($switch->from_provider_model_id)->toBe($pinned->id)
        ->and($switch->to_provider_model_id)->toBe(settingsDefaultId(ModelRole::Embeddings))
        ->and(settingsOverrideId($this->realm, ModelRole::Embeddings))->toBe($pinned->id);
});

it('removes an embeddings pin on the default model without a switch', function () {
    Illuminate\Support\Facades\Queue::fake();
    RealmModelSetting::query()->create(['realm_id' => $this->realm->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => settingsDefaultId(ModelRole::Embeddings)]);

    $result = $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, null);

    expect($result)->toBeNull()
        ->and(settingsOverrideId($this->realm, ModelRole::Embeddings))->toBeNull()
        ->and(App\Models\EmbeddingSwitch::query()->exists())->toBeFalse();
});

it('passes on the refusal of a second switch for the realm', function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, settingsEmbeddingsModel('bge-m3'));

    expect(fn () => $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, settingsEmbeddingsModel('mxbai')))
        ->toThrow(App\ModelProviders\Exceptions\EmbeddingSwitchRefused::class, 'already switching');
});

it('refuses an external embeddings model for a local-only realm without starting a switch', function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->realm->forceFill(['local_models_only' => true])->save();

    expect(fn () => $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, settingsEmbeddingsModel('remote-embed', 'eu')))
        ->toThrow(ModelSettingRefused::class, 'only allows local models');

    expect(App\Models\EmbeddingSwitch::query()->exists())->toBeFalse();
});

it('gives an overview of the defaults and each realm per role', function () {
    Illuminate\Support\Facades\Queue::fake();
    $films = Realm::factory()->create(['name' => 'Films']);
    $films->forceFill(['local_models_only' => true])->save();
    $remote = settingsChatModel('remote-chat', 'eu');
    $remote->provider->update(['forwards_upstream' => true]);
    settingsChatModel('sleeping-chat', enabled: false);
    settingsModel('no-tools', 'local', ['structured_output' => true]);
    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Query, $remote);
    $switch = $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, settingsEmbeddingsModel('bge-m3'));
    $switch->update(['total' => 10, 'embedded' => 4]);
    $seededChat = settingsDefaultId(ModelRole::Query);

    $overview = $this->settings->overview();

    expect(collect($overview->realms)->pluck('name')->all())->toBe(['Films', 'Music']);

    $defaultQuery = $overview->for(null, ModelRole::Query);
    expect($defaultQuery['model']->id)->toBe($seededChat)
        ->and($defaultQuery['inherited'])->toBeFalse()
        ->and($defaultQuery['selectable']->pluck('name')->sort()->values()->all())->toBe(collect([ProviderModel::query()->find($seededChat)->name, 'remote-chat'])->sort()->values()->all())
        ->and($defaultQuery['leaves'])->toBe('Nothing.')
        ->and($defaultQuery['switch'])->toBeNull();

    $musicQuery = $overview->for($this->realm, ModelRole::Query);
    expect($musicQuery['model']->id)->toBe($remote->id)
        ->and($musicQuery['inherited'])->toBeFalse()
        ->and($musicQuery['leaves'])->toContain('go to Settings provider remote-chat in the EU.')
        ->and($musicQuery['leaves'])->toContain('forwards each request to an upstream model host');

    $musicExtraction = $overview->for($this->realm, ModelRole::Extraction);
    expect($musicExtraction['model']->id)->toBe(settingsDefaultId(ModelRole::Extraction))
        ->and($musicExtraction['inherited'])->toBeTrue();

    $musicEmbeddings = $overview->for($this->realm, ModelRole::Embeddings);
    expect($musicEmbeddings['model']->id)->toBe(settingsDefaultId(ModelRole::Embeddings))
        ->and($musicEmbeddings['switch']->is($switch))->toBeTrue()
        ->and([$musicEmbeddings['switch']->embedded, $musicEmbeddings['switch']->total])->toBe([4, 10])
        ->and($overview->for($this->realm, ModelRole::Query)['switch'])->toBeNull();

    $filmsQuery = $overview->for($films, ModelRole::Query);
    expect($filmsQuery['selectable']->pluck('name')->all())->not->toContain('remote-chat')
        ->and($filmsQuery['selectable']->pluck('name')->all())->not->toContain('sleeping-chat')
        ->and($filmsQuery['selectable']->pluck('name')->all())->not->toContain('no-tools')
        ->and($filmsQuery['inherited'])->toBeTrue();
});

it('shows a failed switch in the overview so it can be retried, but not a finished one', function () {
    Illuminate\Support\Facades\Queue::fake();
    $switch = $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, settingsEmbeddingsModel('bge-m3'));

    $switch->update(['status' => App\ModelProviders\EmbeddingSwitchStatus::Failed]);
    expect($this->settings->overview()->for($this->realm, ModelRole::Embeddings)['switch']->is($switch))->toBeTrue();

    $switch->update(['status' => App\ModelProviders\EmbeddingSwitchStatus::Done]);
    expect($this->settings->overview()->for($this->realm, ModelRole::Embeddings)['switch'])->toBeNull();
});

it('has no resolved model for a local-only realm that would resolve to an external default', function () {
    Illuminate\Support\Facades\DB::table('realms')->where('id', $this->realm->id)->update(['local_models_only' => true]);
    Illuminate\Support\Facades\DB::table('model_role_defaults')->where('role', 'query')->update(['provider_model_id' => settingsChatModel('remote', 'us')->id]);

    $entry = $this->settings->overview()->for($this->realm->fresh(), ModelRole::Query);

    expect($entry['model'])->toBeNull()
        ->and($entry['inherited'])->toBeTrue()
        ->and($entry['leaves'])->toBe('Nothing.');
});

it('refuses local-only while an open embedding switch moves the realm to an external model', function () {
    Illuminate\Support\Facades\Queue::fake();
    $this->settings->setForRealm($this->admin, $this->realm, ModelRole::Embeddings, settingsModel('remote-embed', 'eu', ['embeddings' => true, 'dimensions' => 16]));

    expect(fn () => $this->settings->setLocalOnly($this->admin, $this->realm, true))->toThrow(ModelSettingRefused::class, 'embeddings');

    expect($this->realm->fresh()->local_models_only)->toBeFalse();
});
