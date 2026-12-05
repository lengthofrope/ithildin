<?php

namespace App\ModelProviders\Drivers;

use App\ModelProviders\ChatDriver;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\Exceptions\ModelAuthenticationFailed;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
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
 * Speaks the OpenAI-compatible HTTP API (OpenRouter EU and similar): /models for the connection check, /embeddings and /chat/completions, with the key as bearer token.
 */
class OpenAiCompatibleDriver implements EmbeddingsDriver, ChatDriver, ToolChatDriver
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
        $this->send('get', $provider, '/models');
    }

    /**
     * {@inheritDoc}
     */
    public function embed(ProviderModel $model, array $inputs, EmbeddingPurpose $purpose): array
    {
        $prefix = (string) ($purpose === EmbeddingPurpose::Document ? $model->document_prefix : $model->query_prefix);

        $body = $this->post($model, '/embeddings', [
            'model' => $model->name,
            'input' => array_map(fn (string $input) => $prefix.$input, $inputs),
        ]);

        return $this->vectors($body['data'] ?? null, count($inputs), $model->dimensions);
    }

    /**
     * {@inheritDoc}
     */
    public function chat(ProviderModel $model, array $messages, ?array $format = null): string
    {
        $body = $this->post($model, '/chat/completions', [
            'model' => $model->name,
            'messages' => $messages,
            ...($format === null ? [] : ['response_format' => [
                'type' => 'json_schema',
                'json_schema' => ['name' => 'response', 'schema' => $format, 'strict' => false],
            ]]),
        ]);

        return $this->message($body)['content'] ?? throw new ModelResponseInvalid('The provider answered /chat/completions without message content.');
    }

    /**
     * {@inheritDoc}
     */
    public function chatWithTools(ProviderModel $model, array $messages, array $tools): ToolChatReply
    {
        $body = $this->post($model, '/chat/completions', [
            'model' => $model->name,
            'messages' => array_map($this->requestMessage(...), $messages),
            ...($tools === [] ? [] : ['tools' => array_map($this->tool(...), $tools)]),
        ]);

        $message = $this->message($body);

        return new ToolChatReply((string) ($message['content'] ?? ''), $this->toolCalls($message['tool_calls'] ?? []));
    }

    /**
     * The first choice's message of a /chat/completions reply.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws ModelResponseInvalid
     */
    private function message(array $body): array
    {
        $message = $body['choices'][0]['message'] ?? null;

        if (! is_array($message)) {
            throw new ModelResponseInvalid('The provider answered /chat/completions without choices.');
        }

        return $message;
    }

    /**
     * The message in the OpenAI format: tool calls with JSON string arguments on assistant messages, the call id on tool results.
     *
     * @return array<string, mixed>
     */
    private function requestMessage(ChatMessage $message): array
    {
        if ($message->role === ChatMessage::TOOL) {
            return ['role' => 'tool', 'tool_call_id' => $message->toolCallId, 'content' => $message->content];
        }

        return [
            'role' => $message->role,
            'content' => $message->content,
            ...($message->toolCalls === [] ? [] : ['tool_calls' => array_map(fn (ToolCall $call) => [
                'id' => $call->id,
                'type' => 'function',
                'function' => ['name' => $call->name, 'arguments' => json_encode($call->arguments === [] ? new stdClass() : $call->arguments, JSON_THROW_ON_ERROR)],
            ], $message->toolCalls)]),
        ];
    }

    /**
     * The tool in the OpenAI function format.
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
     * Map the reply's tool calls to tool calls.
     *
     * @return list<ToolCall>
     *
     * @throws ModelResponseInvalid
     */
    private function toolCalls(mixed $calls): array
    {
        if (! is_array($calls) || ! array_is_list($calls)) {
            throw new ModelResponseInvalid('The provider answered with tool calls that are not a list.');
        }

        return array_map($this->toolCall(...), $calls);
    }

    /**
     * Map one tool call, decoding its JSON string arguments into an argument object.
     *
     * @throws ModelResponseInvalid
     */
    private function toolCall(mixed $call): ToolCall
    {
        $name = is_array($call) ? ($call['function']['name'] ?? null) : null;

        if (! is_string($name) || $name === '') {
            throw new ModelResponseInvalid('The provider answered with a tool call without a function name.');
        }

        $raw = $call['function']['arguments'] ?? '{}';
        $arguments = is_string($raw) ? json_decode($raw === '' ? '{}' : $raw, true) : null;

        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            throw new ModelResponseInvalid("The provider answered with arguments for {$name} that are not a JSON object.");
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
     * Send a GET or POST request with the bearer key and return the decoded JSON body.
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
            $request = $this->http->timeout($this->timeoutSeconds)->acceptJson()->asJson()->withToken((string) $provider->api_key);
            $response = $method === 'get' ? $request->get($url) : $request->post($url, $payload);
        } catch (ConnectionException $exception) {
            if (str_contains($exception->getMessage(), 'cURL error 28')) {
                throw new ModelTimeout("The provider did not answer within {$this->timeoutSeconds} seconds at {$url}.", previous: $exception);
            }

            throw new ModelCallFailed("The provider could not be reached at {$url}: {$exception->getMessage()}", previous: $exception);
        }

        if (ModelAuthenticationFailed::covers($response->status())) {
            throw new ModelAuthenticationFailed($response->status(), $response->body());
        }

        if (! $response->successful()) {
            throw new ModelHttpError($response->status(), $response->body());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new ModelResponseInvalid("The provider answered {$path} without a JSON object.");
        }

        return $body;
    }

    /**
     * Validate that the data holds one numeric vector of the expected dimension per input, restore the input order by index and return floats.
     *
     * @return list<list<float>>
     *
     * @throws ModelResponseInvalid
     */
    private function vectors(mixed $data, int $count, ?int $dimensions): array
    {
        if (! is_array($data) || ! array_is_list($data) || count($data) !== $count) {
            throw new ModelResponseInvalid("The provider returned no list of {$count} embeddings.");
        }

        usort($data, fn (mixed $a, mixed $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));

        return array_map(function (mixed $item) use ($dimensions): array {
            $vector = is_array($item) ? ($item['embedding'] ?? null) : null;

            if (! is_array($vector) || ! array_is_list($vector) || ($dimensions !== null && count($vector) !== $dimensions)) {
                throw new ModelResponseInvalid($dimensions === null
                    ? 'The provider returned an embedding that is not a list of numbers.'
                    : "The provider returned an embedding that is not a vector of {$dimensions} numbers.");
            }

            foreach ($vector as $value) {
                if (! is_int($value) && ! is_float($value)) {
                    throw new ModelResponseInvalid('The provider returned an embedding with a non-numeric value.');
                }
            }

            return array_map(floatval(...), $vector);
        }, $data);
    }
}
