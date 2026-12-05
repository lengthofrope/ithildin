<?php

use App\ModelProviders\DriverRegistry;
use App\ModelProviders\Drivers\AnthropicDriver;
use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\Drivers\OpenAiCompatibleDriver;
use App\Providers\AppServiceProvider;

/**
 * The timeout a driver was built with.
 */
function driverTimeout(object $driver): int
{
    return (new ReflectionProperty($driver, 'timeoutSeconds'))->getValue($driver);
}

beforeEach(function () {
    config(['ithildin.providers.timeout' => 42, 'ithildin.ollama.timeout' => 99]);
    (new AppServiceProvider(app()))->register();
});

it('registers the three v1 drivers', function () {
    expect(app(DriverRegistry::class)->names())->toBe(['ollama', 'openai_compatible', 'anthropic']);
});

it('builds the external drivers with the provider timeout and Ollama with its own', function () {
    $registry = app(DriverRegistry::class);

    expect($registry->driver('openai_compatible'))->toBeInstanceOf(OpenAiCompatibleDriver::class)
        ->and(driverTimeout($registry->driver('openai_compatible')))->toBe(42)
        ->and($registry->driver('anthropic'))->toBeInstanceOf(AnthropicDriver::class)
        ->and(driverTimeout($registry->driver('anthropic')))->toBe(42)
        ->and($registry->driver('ollama'))->toBeInstanceOf(OllamaDriver::class)
        ->and(driverTimeout($registry->driver('ollama')))->toBe(99);
});
