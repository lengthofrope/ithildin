<?php

use App\ModelProviders\ProviderAdministration;
use App\Models\ModelProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Create a provider with the key through the administration.
 */
function providerWithKey(?string $key): ModelProvider
{
    return app(ProviderAdministration::class)->create(User::factory()->globalAdmin()->create(), [
        'name' => 'Keyed provider',
        'driver' => 'openai_compatible',
        'base_url' => 'https://keyed.example/v1',
        'data_location' => 'eu',
        'api_key' => $key,
    ]);
}

it('never stores the plain key and decrypts the stored value to it', function () {
    $provider = providerWithKey('sk-or-v1-abcdef123456');

    $stored = DB::table('model_providers')->where('id', $provider->id)->value('api_key');

    expect($stored)->not->toBe('sk-or-v1-abcdef123456')
        ->and($stored)->not->toContain('abcdef123456')
        ->and(Crypt::decryptString($stored))->toBe('sk-or-v1-abcdef123456');
});

it('masks the key down to its last four characters', function () {
    expect(providerWithKey('sk-or-v1-abcdef123456')->maskedKey())->toBe('••••3456');
});

it('shows nothing of a key of eight characters or less', function (string $key) {
    expect(providerWithKey($key)->maskedKey())->toBe('••••');
})->with(['ab', 'abcd', 'abcd1234']);

it('has no masked key without a key', function () {
    expect(providerWithKey(null)->maskedKey())->toBeNull();
});

it('never puts the key in its array or JSON form', function () {
    $provider = providerWithKey('sk-or-v1-abcdef123456')->fresh();

    expect($provider->toArray())->not->toHaveKey('api_key')
        ->and($provider->toJson())->not->toContain('abcdef123456');
});
