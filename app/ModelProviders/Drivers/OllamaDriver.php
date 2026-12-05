<?php

namespace App\ModelProviders\Drivers;

use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelAuthenticationFailed;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ChatDriver;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolChatDriver;
use App\ModelProviders\ToolChatReply;
use App\ModelProviders\ToolDefinition;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use stdClass;

/**
 * Speaks the Ollama HTTP API: /api/tags for the connection check, /api/embed for embeddings and /api/chat for chat and the tokens-per-second measurement.
 */
class OllamaDriver implements EmbeddingsDriver, ChatDriver, ToolChatDriver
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
            ...$this->options($model),
        ]);

        return $this->content($body);
    }

    /**
     * {@inheritDoc}
     */
    public function chatWithTools(ProviderModel $model, array $messages, array $tools): ToolChatReply
    {
        $body = $this->post($model, '/api/chat', [
            'model' => $model->name,
            'messages' => array_map($this->message(...), $messages),
            ...($tools === [] ? [] : ['tools' => array_map($this->tool(...), $tools)]),
            'stream' => false,
            'think' => false,
            ...$this->options($model),
        ]);

        return new ToolChatReply($this->content($body), $this->toolCalls($body['message']['tool_calls'] ?? []));
    }

    /**
     * Generate a reply to the prompt and return the model's generation speed in tokens per second, from eval_count and eval_duration (nanoseconds).
     *
     * @throws ModelCallFailed
     */
    public function measure(ProviderModel $model, string $prompt): float
    {
        $body = $this->post($model, '/api/chat', [
            'model' => $model->name,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'stream' => false,
            'think' => false,
            ...$this->options($model),
        ]);

        $count = $body['eval_count'] ?? null;
        $duration = $body['eval_duration'] ?? null;

        if (! is_int($count) || ! is_int($duration) || $duration <= 0) {
            throw new ModelResponseInvalid('Ollama answered /api/chat without eval_count and eval_duration.');
        }

        return $count / ($duration / 1_000_000_000);
    }

    /**
     * The request options for the model: its context size as num_ctx when it has one.
     *
     * @return array<string, mixed>
     */
    private function options(ProviderModel $model): array
    {
        return $model->context_size > 0 ? ['options' => ['num_ctx' => $model->context_size]] : [];
    }

    /**
     * The message content of a /api/chat reply.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws ModelResponseInvalid
     */
    private function content(array $body): string
    {
        $content = $body['message']['content'] ?? null;

        if (! is_string($content)) {
            throw new ModelResponseInvalid('Ollama answered /api/chat without message content.');
        }

        return $content;
    }

    /**
     * The message in Ollama's format: tool calls on assistant messages, the tool name on tool results.
     *
     * @return array<string, mixed>
     */
    private function message(ChatMessage $message): array
    {
        return [
            'role' => $message->role,
            'content' => $message->content,
            ...($message->toolCalls === [] ? [] : ['tool_calls' => array_map(fn (ToolCall $call) => [
                'function' => ['name' => $call->name, 'arguments' => $call->arguments === [] ? new stdClass() : $call->arguments],
            ], $message->toolCalls)]),
            ...($message->role === ChatMessage::TOOL ? ['tool_name' => $message->toolName] : []),
        ];
    }

    /**
     * The tool in Ollama's function format.
     *
     * @return array<string, mixed>
     */
    private function tool(ToolDefinition $tool): array
    {
        return [
            'type' => 'function',
            'function' => ['name' => $tool->name, 'description' => $tool->description, 'parameters' => $tool->parameters],
        ];
    }

    /**
     * Map Ollama's tool calls to tool calls, keeping an id the model sends and generating one otherwise.
     *
     * @return list<ToolCall>
     *
     * @throws ModelResponseInvalid
     */
    private function toolCalls(mixed $calls): array
    {
        if (! is_array($calls) || ! array_is_list($calls)) {
            throw new ModelResponseInvalid('Ollama answered with tool calls that are not a list.');
        }

        return array_map($this->toolCall(...), $calls);
    }

    /**
     * Map one of Ollama's tool calls; missing arguments read as an empty argument object.
     *
     * @throws ModelResponseInvalid
     */
    private function toolCall(mixed $call): ToolCall
    {
        $name = is_array($call) ? ($call['function']['name'] ?? null) : null;

        if (! is_string($name) || $name === '') {
            throw new ModelResponseInvalid('Ollama answered with a tool call without a function name.');
        }

        $arguments = $call['function']['arguments'] ?? [];

        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw new ModelResponseInvalid("Ollama answered with arguments for {$name} that are not an object.");
        }

        $id = $call['id'] ?? null;

        return new ToolCall(is_string($id) && $id !== '' ? $id : 'call_'.bin2hex(random_bytes(6)), $name, $arguments);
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

        if (ModelAuthenticationFailed::covers($response->status())) {
            throw new ModelAuthenticationFailed($response->status(), $response->body());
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
