<?php

namespace App\ModelProviders\Drivers;

use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ChatDriver;
use App\ModelProviders\EmbeddingsDriver;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * Speaks the Ollama HTTP API: /api/tags for the connection check, /api/embed for embeddings and /api/chat for chat.
 */
class OllamaDriver implements EmbeddingsDriver, ChatDriver
{
    /**
     * Create the driver with the HTTP client and the request timeout in seconds.
     */
    public function __construct(private readonly HttpFactory $http, private readonly int $timeoutSeconds)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function check(ModelProvider $provider): void
    {
        $this->send('get', $provider, '/api/tags');
    }

    /**
     * {@inheritDoc}
     */
    public function embed(ProviderModel $model, array $inputs, EmbeddingPurpose $purpose): array
    {
        $prefix = (string) ($purpose === EmbeddingPurpose::Document ? $model->document_prefix : $model->query_prefix);

        $body = $this->post($model, '/api/embed', [
            'model' => $model->name,
            'input' => array_map(fn (string $input) => $prefix.$input, $inputs),
        ]);

        return $this->vectors($body['embeddings'] ?? null, count($inputs), $model->dimensions);
    }

    /**
     * {@inheritDoc}
     */
    public function chat(ProviderModel $model, array $messages, ?array $format = null): string
    {
        $body = $this->post($model, '/api/chat', [
            'model' => $model->name,
            'messages' => $messages,
            'stream' => false,
            'think' => false,
            ...($format === null ? [] : ['format' => $format]),
            ...($model->context_size > 0 ? ['options' => ['num_ctx' => $model->context_size]] : []),
        ]);

        $content = $body['message']['content'] ?? null;

        if (! is_string($content)) {
            throw new ModelResponseInvalid('Ollama answered /api/chat without message content.');
        }

        return $content;
    }

    /**
     * Post the payload to the model's provider and return the decoded JSON body.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ModelCallFailed
     */
    private function post(ProviderModel $model, string $path, array $payload): array
    {
        return $this->send('post', $model->provider, $path, $payload);
    }

    /**
     * Send a GET or POST request to the provider's endpoint and return the decoded JSON body.
     *
     * @param  'get'|'post'  $method
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ModelCallFailed
     */
    private function send(string $method, ModelProvider $provider, string $path, array $payload = []): array
    {
        $url = rtrim($provider->base_url, '/').$path;

        try {
            $request = $this->http->timeout($this->timeoutSeconds)->acceptJson()->asJson();
            $response = $method === 'get' ? $request->get($url) : $request->post($url, $payload);
        } catch (ConnectionException $exception) {
            if (str_contains($exception->getMessage(), 'cURL error 28')) {
                throw new ModelTimeout("Ollama did not answer within {$this->timeoutSeconds} seconds at {$url}.", previous: $exception);
            }

            throw new ModelCallFailed("Ollama could not be reached at {$url}: {$exception->getMessage()}", previous: $exception);
        }

        if (! $response->successful()) {
            throw new ModelHttpError($response->status(), $response->body());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new ModelResponseInvalid("Ollama answered {$path} without a JSON object.");
        }

        return $body;
    }

    /**
     * Validate that the embeddings hold one numeric vector of the expected dimension per input and return them as floats.
     *
     * @return list<list<float>>
     *
     * @throws ModelResponseInvalid
     */
    private function vectors(mixed $embeddings, int $count, ?int $dimensions): array
    {
        if (! is_array($embeddings) || ! array_is_list($embeddings) || count($embeddings) !== $count) {
            throw new ModelResponseInvalid("Ollama returned no list of {$count} embeddings.");
        }

        return array_map(function (mixed $vector) use ($dimensions): array {
            if (! is_array($vector) || ! array_is_list($vector) || ($dimensions !== null && count($vector) !== $dimensions)) {
                throw new ModelResponseInvalid($dimensions === null
                    ? 'Ollama returned an embedding that is not a list of numbers.'
                    : "Ollama returned an embedding that is not a vector of {$dimensions} numbers.");
            }

            foreach ($vector as $value) {
                if (! is_int($value) && ! is_float($value)) {
                    throw new ModelResponseInvalid('Ollama returned an embedding with a non-numeric value.');
                }
            }

            return array_map(floatval(...), $vector);
        }, $embeddings);
    }
}
