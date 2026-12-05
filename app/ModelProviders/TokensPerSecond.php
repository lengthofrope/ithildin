<?php

namespace App\ModelProviders;

use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;

/**
 * Measures how fast the local Ollama query model generates, timing a fixed prompt, and records the result in provider_checks.
 */
class TokensPerSecond
{
    public const PROMPT = 'Write three short sentences about moonlight on a river.';

    /**
     * Create the measurement on top of the provider factory and the registered drivers.
     */
    public function __construct(private readonly ModelClientFactory $factory, private readonly DriverRegistry $drivers)
    {
    }

    /**
     * Time the prompt on the default query model and record the outcome; a failing call is recorded as a failed check.
     *
     * @throws TokensPerSecondRefused when the query model is not on a local Ollama provider
     */
    public function measure(): ProviderCheck
    {
        $model = $this->factory->model(ModelRole::Query, null);
        $driver = $this->localOllama($model);
        $started = hrtime(true);

        try {
            $rate = $driver->measure($model, self::PROMPT);
            $message = sprintf('%.1f tokens per second on "%s".', $rate, $model->name);
        } catch (ModelCallFailed $failure) {
            $rate = null;
            $message = $failure->getMessage();
        }

        return ProviderCheck::query()->create([
            'model_provider_id' => $model->model_provider_id,
            'provider_model_id' => $model->id,
            'kind' => ProviderCheck::KIND_TOKENS_PER_SECOND,
            'succeeded' => $rate !== null,
            'message' => $message,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'tokens_per_second' => $rate === null ? null : round($rate, 1),
        ]);
    }

    /**
     * The Ollama driver of the model's provider.
     *
     * @throws TokensPerSecondRefused when the provider is not local or not on the Ollama driver
     */
    private function localOllama(ProviderModel $model): OllamaDriver
    {
        $driver = $this->drivers->driver($model->provider->driver);

        if ($model->provider->data_location !== DataLocation::Local || ! $driver instanceof OllamaDriver) {
            throw new TokensPerSecondRefused("Tokens per second are only measured on a local Ollama model; \"{$model->name}\" runs on \"{$model->provider->name}\".");
        }

        return $driver;
    }
}
