<?php

use App\ModelProviders\DataLocation;
use App\ModelProviders\ProviderAdministration;
use App\Models\ModelProvider;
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
