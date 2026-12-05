<?php

namespace App\ModelProviders;

use App\ModelProviders\Exceptions\ModelAuthenticationFailed;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\Models\ModelProvider;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;

/**
 * Tests a provider for the admin: a connection check plus one short sample call, recorded in provider_checks because it belongs to no realm.
 */
class ProviderTester
{
    public const SAMPLE_PROMPT = 'Reply with OK';

    /**
     * Create the tester on top of the registered drivers.
     */
    public function __construct(private readonly DriverRegistry $drivers)
    {
    }

    /**
     * Check the connection, then chat with the first chat model or, without one, embed one text with the first embeddings model; a failing call becomes a failed result, never an exception.
     */
    public function test(ModelProvider $provider): ProviderTestResult
    {
        $started = hrtime(true);
        $model = $this->sampleModel($provider);
        [$succeeded, $message] = $this->run($provider, $model);

        $result = new ProviderTestResult($succeeded, $message, $model, (int) round((hrtime(true) - $started) / 1_000_000));
        $this->record($provider, $result);

        return $result;
    }

    /**
     * Run the check and the sample call and return whether they passed with the message for the admin.
     *
     * @return array{bool, string}
     */
    private function run(ModelProvider $provider, ?ProviderModel $model): array
    {
        $driver = $this->drivers->driver($provider->driver);

        try {
            $driver->check($provider);
        } catch (ModelCallFailed $failure) {
            return [false, $this->describe($failure)];
        }

        if ($model === null) {
            return [true, 'Connected. There is no model to try.'];
        }

        try {
            return [true, 'Connected. '.$this->sample($driver, $model)];
        } catch (ModelCallFailed $failure) {
            return [false, "Connected. Model \"{$model->name}\" failed: ".$this->describe($failure)];
        }
    }

    /**
     * Make the sample call on the model and describe its answer.
     *
     * @throws ModelCallFailed
     */
    private function sample(ModelDriver $driver, ProviderModel $model): string
    {
        if (! $model->embeddings && $driver instanceof ChatDriver) {
            $reply = $driver->chat($model, [['role' => 'user', 'content' => self::SAMPLE_PROMPT]]);

            return "Model \"{$model->name}\" replied: ".mb_substr(trim($reply), 0, 200);
        }

        if (! $driver instanceof EmbeddingsDriver) {
            return "Model \"{$model->name}\" cannot be tried on the \"{$model->provider->driver}\" driver.";
        }

        $vectors = $driver->embed($model, [self::SAMPLE_PROMPT], EmbeddingPurpose::Query);

        return "Model \"{$model->name}\" returned a vector of ".count($vectors[0] ?? []).' numbers.';
    }

    /**
     * The model to try: the first chat model, else the first embeddings model, else none.
     */
    private function sampleModel(ModelProvider $provider): ?ProviderModel
    {
        $models = $provider->models()->orderBy('id')->get();

        return $models->firstWhere('embeddings', false) ?? $models->first();
    }

    /**
     * The admin-facing text for a failed call; a refused key gets a clear sentence.
     */
    private function describe(ModelCallFailed $failure): string
    {
        return $failure instanceof ModelAuthenticationFailed
            ? "The provider refused the API key (HTTP {$failure->status})."
            : $failure->getMessage();
    }

    /**
     * Record the result as a test row in provider_checks.
     */
    private function record(ModelProvider $provider, ProviderTestResult $result): void
    {
        ProviderCheck::query()->create([
            'model_provider_id' => $provider->id,
            'provider_model_id' => $result->model?->id,
            'kind' => ProviderCheck::KIND_TEST,
            'succeeded' => $result->succeeded,
            'message' => $result->message,
            'duration_ms' => $result->durationMs,
        ]);
    }
}
