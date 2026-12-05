<?php

namespace App\ModelProviders\Drivers;

use App\ModelProviders\ChatDriver;
use App\ModelProviders\ChatMessage;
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
 * Speaks the Anthropic Messages API: GET /v1/models for the connection check and POST /v1/messages for chat. It has no embeddings.
 */
class AnthropicDriver implements ChatDriver, ToolChatDriver
{
    public const int MAX_TOKENS = 4096;

    private const string API_VERSION = '2023-06-01';

    private const string STRUCTURED_TOOL = 'respond';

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
        $this->send('get', $provider, '/v1/models');
    }

    /**
     * {@inheritDoc}
     */
    public function chat(ProviderModel $model, array $messages, ?array $format = null): string
    {
        $conversation = array_map(
            fn (array $message) => $message['role'] === ChatMessage::SYSTEM
                ? ChatMessage::system($message['content'])
                : ($message['role'] === ChatMessage::ASSISTANT ? ChatMessage::assistant($message['content']) : ChatMessage::user($message['content'])),
            $messages,
        );

        if ($format === null) {
            return $this->chatWithTools($model, $conversation, [])->content;
        }

        $tool = new ToolDefinition(self::STRUCTURED_TOOL, 'Reply with a JSON object that follows the schema.', $format);
        $body = $this->post($model, [
            ...$this->conversation($model, $conversation),
            'tools' => [$this->tool($tool)],
            'tool_choice' => ['type' => 'tool', 'name' => self::STRUCTURED_TOOL],
        ]);

        if (($body['stop_reason'] ?? null) === 'max_tokens') {
            throw new ModelResponseInvalid(sprintf('Anthropic cut the structured reply off at the token limit of %d.', self::MAX_TOKENS));
        }

        foreach ($this->toolCalls($body) as $call) {
            if ($call->name === self::STRUCTURED_TOOL) {
                return json_encode($call->arguments === [] ? new stdClass() : $call->arguments, JSON_THROW_ON_ERROR);
            }
        }

        throw new ModelResponseInvalid('Anthropic answered a structured request without the forced tool call.');
    }

    /**
     * {@inheritDoc}
     */
    public function chatWithTools(ProviderModel $model, array $messages, array $tools): ToolChatReply
    {
        $body = $this->post($model, [
            ...$this->conversation($model, $messages),
            ...($tools === [] ? [] : ['tools' => array_map($this->tool(...), $tools)]),
        ]);
        $calls = $this->toolCalls($body);

        if ($calls !== [] && ($body['stop_reason'] ?? null) === 'max_tokens') {
            throw new ModelResponseInvalid(sprintf('Anthropic cut a tool call off at the token limit of %d.', self::MAX_TOKENS));
        }

        return new ToolChatReply($this->text($body), $calls);
    }

    /**
     * The model, token limit, system text and messages of a /v1/messages request.
     *
     * @param  list<ChatMessage>  $messages
     * @return array<string, mixed>
     */
    private function conversation(ProviderModel $model, array $messages): array
    {
        $system = array_map(
            fn (ChatMessage $message) => $message->content,
            array_values(array_filter($messages, fn (ChatMessage $message) => $message->role === ChatMessage::SYSTEM)),
        );

        return [
            'model' => $model->name,
            'max_tokens' => self::MAX_TOKENS,
            ...($system === [] ? [] : ['system' => implode("\n\n", $system)]),
            'messages' => $this->messages($messages),
        ];
    }

    /**
     * The non-system messages in Anthropic's format; consecutive tool results share one user message.
     *
     * @param  list<ChatMessage>  $messages
     * @return list<array<string, mixed>>
     */
    private function messages(array $messages): array
    {
        $mapped = [];

        foreach ($messages as $message) {
            if ($message->role === ChatMessage::SYSTEM) {
                continue;
            }

            if ($message->role === ChatMessage::TOOL) {
                $result = ['type' => 'tool_result', 'tool_use_id' => $message->toolCallId, 'content' => $message->content];
                $last = array_key_last($mapped);

                if ($last !== null && $mapped[$last]['role'] === 'user' && is_array($mapped[$last]['content']) && ($mapped[$last]['content'][0]['type'] ?? null) === 'tool_result') {
                    $mapped[$last]['content'][] = $result;
                } else {
                    $mapped[] = ['role' => 'user', 'content' => [$result]];
                }

                continue;
            }

            $mapped[] = ['role' => $message->role, 'content' => $message->toolCalls === [] ? $message->content : $this->assistantBlocks($message)];
        }

        return $mapped;
    }

    /**
     * The content blocks of an assistant message with tool calls: its text, then one tool_use block per call.
     *
     * @return list<array<string, mixed>>
     */
    private function assistantBlocks(ChatMessage $message): array
    {
        return [
            ...($message->content === '' ? [] : [['type' => 'text', 'text' => $message->content]]),
            ...array_map(fn (ToolCall $call) => [
                'type' => 'tool_use',
                'id' => $call->id,
                'name' => $call->name,
                'input' => $call->arguments === [] ? new stdClass() : $call->arguments,
            ], $message->toolCalls),
        ];
    }

    /**
     * The tool in Anthropic's format.
     *
     * @return array<string, mixed>
     */
    private function tool(ToolDefinition $tool): array
    {
        return ['name' => $tool->name, 'description' => $tool->description, 'input_schema' => $tool->parameters];
    }

    /**
     * The text blocks of the reply joined together.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws ModelResponseInvalid
     */
    private function text(array $body): string
    {
        return implode('', array_map(
            fn (array $block) => (string) ($block['text'] ?? ''),
            array_values(array_filter($this->blocks($body), fn (array $block) => ($block['type'] ?? null) === 'text')),
        ));
    }

    /**
     * The tool_use blocks of the reply as tool calls.
     *
     * @param  array<string, mixed>  $body
     * @return list<ToolCall>
     *
     * @throws ModelResponseInvalid
     */
    private function toolCalls(array $body): array
    {
        $calls = [];

        foreach ($this->blocks($body) as $block) {
            if (($block['type'] ?? null) !== 'tool_use') {
                continue;
            }

            $id = $block['id'] ?? null;
            $name = $block['name'] ?? null;
            $input = $block['input'] ?? [];

            if (! is_string($id) || $id === '' || ! is_string($name) || $name === '') {
                throw new ModelResponseInvalid('Anthropic answered with a tool_use block without an id or a name.');
            }

            if (! is_array($input) || ($input !== [] && array_is_list($input))) {
                throw new ModelResponseInvalid("Anthropic answered with input for {$name} that is not an object.");
            }

            $calls[] = new ToolCall($id, $name, $input);
        }

        return $calls;
    }

    /**
     * The content blocks of a reply, each an array. An empty list is valid only when the reply ended the turn.
     *
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     *
     * @throws ModelResponseInvalid
     */
    private function blocks(array $body): array
    {
        $content = $body['content'] ?? null;

        if (is_array($content) && $content === [] && ($body['stop_reason'] ?? null) === 'end_turn') {
            return [];
        }

        if (! is_array($content) || $content === [] || ! array_is_list($content)) {
            throw new ModelResponseInvalid('Anthropic answered /v1/messages without content blocks.');
        }

        return array_values(array_filter($content, is_array(...)));
    }

    /**
     * Post the payload to /v1/messages and return the decoded JSON body.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ModelCallFailed
     */
    private function post(ProviderModel $model, array $payload): array
    {
        return $this->send('post', $model->provider, '/v1/messages', $payload);
    }

    /**
     * Send a GET or POST request with the key and API version and return the decoded JSON body.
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
            $request = $this->http->timeout($this->timeoutSeconds)->acceptJson()->asJson()->withHeaders([
                'x-api-key' => (string) $provider->api_key,
                'anthropic-version' => self::API_VERSION,
            ]);
            $response = $method === 'get' ? $request->get($url) : $request->post($url, $payload);
        } catch (ConnectionException $exception) {
            if (str_contains($exception->getMessage(), 'cURL error 28')) {
                throw new ModelTimeout("Anthropic did not answer within {$this->timeoutSeconds} seconds at {$url}.", previous: $exception);
            }

            throw new ModelCallFailed("Anthropic could not be reached at {$url}: {$exception->getMessage()}", previous: $exception);
        }

        if (ModelAuthenticationFailed::covers($response->status())) {
            throw new ModelAuthenticationFailed($response->status(), $response->body());
        }

        if (! $response->successful()) {
            throw new ModelHttpError($response->status(), $response->body());
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new ModelResponseInvalid("Anthropic answered {$path} without a JSON object.");
        }

        return $body;
    }
}
