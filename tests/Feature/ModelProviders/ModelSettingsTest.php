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
