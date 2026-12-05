<?php

use App\ModelProviders\ChatDriver;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\DriverRegistry;
use App\ModelProviders\Drivers\AnthropicDriver;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\Exceptions\ModelAuthenticationFailed;
use App\ModelProviders\Exceptions\ModelCapabilityMissing;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelDriver;
use App\ModelProviders\ModelRole;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolChatDriver;
use App\ModelProviders\ToolDefinition;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use App\Models\Realm;
use App\Models\RealmModelSetting;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->provider = ModelProvider::query()->create([
        'name' => 'Anthropic test',
        'driver' => 'anthropic',
        'base_url' => 'https://api.anthropic.test',
        'api_key' => 'sk-ant-secret',
        'enabled' => true,
        'data_location' => 'us',
    ]);
    $this->model = ProviderModel::query()->create([
        'model_provider_id' => $this->provider->id,
        'name' => 'claude-sonnet-test',
        'tool_calling' => true,
        'structured_output' => true,
        'context_size' => 200000,
    ]);
    $this->driver = new AnthropicDriver(app(HttpFactory::class), 30);
});

/**
 * A /v1/messages reply with the given content blocks.
 *
 * @param  list<array<string, mixed>>  $content
 */
function messagesReply(array $content): mixed
{
    return Http::response(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'content' => $content, 'stop_reason' => 'end_turn']);
}

/**
 * The find_entity tool as offered to the model.
 */
function anthropicFindEntityTool(): ToolDefinition
{
    return new ToolDefinition('find_entity', 'Find an entity by name.', [
        'type' => 'object',
        'properties' => ['name' => ['type' => 'string']],
        'required' => ['name'],
    ]);
}

it('implements the connection check, chat and tool chat but not embeddings', function () {
    expect($this->driver)->toBeInstanceOf(ModelDriver::class)
        ->toBeInstanceOf(ChatDriver::class)
        ->toBeInstanceOf(ToolChatDriver::class)
        ->not->toBeInstanceOf(EmbeddingsDriver::class);
});

it('checks the connection with GET /v1/models and sends the key and version', function () {
    Http::fake(['api.anthropic.test/*' => Http::response(['data' => []])]);

    $this->driver->check($this->provider);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://api.anthropic.test/v1/models'
        && $request->header('x-api-key') === ['sk-ant-secret']
        && $request->header('anthropic-version') === ['2023-06-01']);
});

it('sends the key and version on every chat request', function () {
    Http::fake(['*' => messagesReply([['type' => 'text', 'text' => 'Hi.']])]);

    $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']]);
    $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.anthropic.test/v1/messages'
        && $request->header('x-api-key') === ['sk-ant-secret']
        && $request->header('anthropic-version') === ['2023-06-01']);
});

it('moves system messages into system, sends max_tokens and joins the text blocks', function () {
    Http::fake(['*' => messagesReply([['type' => 'text', 'text' => 'Both '], ['type' => 'text', 'text' => 'like jazz.']])]);

    $content = $this->driver->chat($this->model, [
        ['role' => 'system', 'content' => 'Answer briefly.'],
        ['role' => 'user', 'content' => 'What do they like?'],
    ]);

    expect($content)->toBe('Both like jazz.');

    Http::assertSent(fn (Request $request) => $request->data() === [
        'model' => 'claude-sonnet-test',
        'max_tokens' => AnthropicDriver::MAX_TOKENS,
        'system' => 'Answer briefly.',
        'messages' => [['role' => 'user', 'content' => 'What do they like?']],
    ]);
});

it('forces one tool whose input schema is the format and returns its input as JSON', function () {
    $format = ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']], 'required' => ['answer']];
    Http::fake(['*' => messagesReply([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'respond', 'input' => ['answer' => 'Jazz']]])]);

    $content = $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']], $format);

    expect(json_decode($content, true))->toBe(['answer' => 'Jazz']);

    Http::assertSent(fn (Request $request) => $request['tool_choice'] === ['type' => 'tool', 'name' => 'respond']
        && $request['tools'][0]['name'] === 'respond'
        && $request['tools'][0]['input_schema'] === $format);
});

it('refuses a structured reply without the forced tool call', function () {
    Http::fake(['*' => messagesReply([['type' => 'text', 'text' => 'Jazz']])]);

    $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']], ['type' => 'object']);
})->throws(ModelResponseInvalid::class);

it('refuses a structured reply cut off at the token limit', function () {
    Http::fake(['*' => Http::response([
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'respond', 'input' => ['answer' => 'Ja']]],
        'stop_reason' => 'max_tokens',
    ])]);

    $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']], ['type' => 'object']);
})->throws(ModelResponseInvalid::class, 'token limit');

it('refuses a tool chat reply whose tool call was cut off at the token limit', function () {
    Http::fake(['*' => Http::response([
        'id' => 'msg_1',
        'type' => 'message',
        'role' => 'assistant',
        'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'find_entity', 'input' => []]],
        'stop_reason' => 'max_tokens',
    ])]);

    $this->driver->chatWithTools($this->model, [ChatMessage::user('Anna?')], [anthropicFindEntityTool()]);
})->throws(ModelResponseInvalid::class, 'token limit');

it('sends the tools as name, description and input schema and parses tool_use blocks', function () {
    Http::fake(['*' => messagesReply([
        ['type' => 'text', 'text' => 'Let me look.'],
        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'find_entity', 'input' => ['name' => 'Anna']],
        ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'find_entity', 'input' => ['name' => 'Ben']],
    ])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('Anna and Ben?')], [anthropicFindEntityTool()]);

    expect($reply->content)->toBe('Let me look.')
        ->and($reply->toolCalls)->toHaveCount(2)
        ->and($reply->toolCalls[0]->id)->toBe('toolu_1')
        ->and($reply->toolCalls[0]->arguments)->toBe(['name' => 'Anna'])
        ->and($reply->toolCalls[1]->id)->toBe('toolu_2');

    Http::assertSent(fn (Request $request) => $request['tools'] === [[
        'name' => 'find_entity',
        'description' => 'Find an entity by name.',
        'input_schema' => anthropicFindEntityTool()->parameters,
    ]]);
});

it('returns a reply with only text and no tool calls', function () {
    Http::fake(['*' => messagesReply([['type' => 'text', 'text' => 'Both like jazz.']])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], [anthropicFindEntityTool()]);

    expect($reply->content)->toBe('Both like jazz.')
        ->and($reply->hasToolCalls())->toBeFalse();
});

it('maps assistant tool calls to tool_use blocks and results to tool_result blocks in one user message', function () {
    Http::fake(['*' => messagesReply([['type' => 'text', 'text' => 'Anna is a cellist.']])]);

    $this->driver->chatWithTools($this->model, [
        ChatMessage::system('You answer from the graph.'),
        ChatMessage::user('Who is Anna?'),
        ChatMessage::assistant('', [
            new ToolCall('toolu_1', 'find_entity', ['name' => 'Anna']),
            new ToolCall('toolu_2', 'list_everything', []),
        ]),
        ChatMessage::toolResult('toolu_1', 'find_entity', '{"nodes":[{"id":"n1"}]}'),
        ChatMessage::toolResult('toolu_2', 'list_everything', 'nothing'),
    ], [anthropicFindEntityTool()]);

    Http::assertSent(fn (Request $request) => $request['system'] === 'You answer from the graph.'
        && json_decode($request->body(), true)['messages'] === [
            ['role' => 'user', 'content' => 'Who is Anna?'],
            ['role' => 'assistant', 'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'find_entity', 'input' => ['name' => 'Anna']],
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'list_everything', 'input' => []],
            ]],
            ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => '{"nodes":[{"id":"n1"}]}'],
                ['type' => 'tool_result', 'tool_use_id' => 'toolu_2', 'content' => 'nothing'],
            ]],
        ]
        && str_contains($request->body(), '"input":{}')
        && ! str_contains($request->body(), '"input":[]'));
});

it('keeps the text of an assistant message that also calls tools', function () {
    Http::fake(['*' => messagesReply([['type' => 'text', 'text' => 'Done.']])]);

    $this->driver->chatWithTools($this->model, [
        ChatMessage::user('Hi'),
        ChatMessage::assistant('Looking.', [new ToolCall('toolu_1', 'find_entity', ['name' => 'Anna'])]),
        ChatMessage::toolResult('toolu_1', 'find_entity', 'ok'),
    ], []);

    Http::assertSent(fn (Request $request) => $request->data()['messages'][1]['content'][0] === ['type' => 'text', 'text' => 'Looking.']
        && ! isset($request['tools']));
});

it('refuses a tool_use block that is malformed', function (array $block) {
    Http::fake(['*' => messagesReply([$block])]);

    $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], [anthropicFindEntityTool()]);
})->with([
    'no name' => [['type' => 'tool_use', 'id' => 'toolu_1', 'input' => ['name' => 'Anna']]],
    'no id' => [['type' => 'tool_use', 'name' => 'find_entity', 'input' => ['name' => 'Anna']]],
    'input as a string' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'find_entity', 'input' => 'Anna']],
    'input as a list' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'find_entity', 'input' => ['Anna']]],
])->throws(ModelResponseInvalid::class);

/**
 * Every request path of the Anthropic driver, as a call on the driver.
 *
 * @return array<string, array{Closure(AnthropicDriver, ProviderModel): mixed}>
 */
function anthropicPaths(): array
{
    return [
        'check' => [fn (AnthropicDriver $driver, ProviderModel $model) => $driver->check($model->provider)],
        'chat' => [fn (AnthropicDriver $driver, ProviderModel $model) => $driver->chat($model, [['role' => 'user', 'content' => 'Hi']])],
        'structured chat' => [fn (AnthropicDriver $driver, ProviderModel $model) => $driver->chat($model, [['role' => 'user', 'content' => 'Hi']], ['type' => 'object'])],
        'tool chat' => [fn (AnthropicDriver $driver, ProviderModel $model) => $driver->chatWithTools($model, [ChatMessage::user('Hi')], [])],
    ];
}

it('raises ModelAuthenticationFailed on 401 on every path', function (Closure $call) {
    Http::fake(['*' => Http::response(['error' => ['message' => 'invalid x-api-key']], 401)]);

    $call($this->driver, $this->model);
})->with(anthropicPaths())->throws(ModelAuthenticationFailed::class);

it('raises ModelHttpError, not an authentication failure, on 429, 529 and 5xx', function (int $status) {
    Http::fake(['*' => Http::response(['error' => ['message' => 'busy']], $status)]);

    expect(fn () => $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']]))
        ->toThrow(fn (ModelHttpError $failure) => expect($failure)->not->toBeInstanceOf(ModelAuthenticationFailed::class)
            ->and($failure->status)->toBe($status));
})->with([429, 529, 500, 503]);

it('raises ModelTimeout on a timeout on every path', function (Closure $call) {
    Http::fake(['*' => fn (Request $request) => Create::rejectionFor(
        new ConnectException('cURL error 28: Operation timed out', $request->toPsrRequest()),
    )]);

    $call($this->driver, $this->model);
})->with(anthropicPaths())->throws(ModelTimeout::class);

it('raises ModelResponseInvalid for a reply without content blocks', function (array $body) {
    Http::fake(['*' => Http::response($body)]);

    $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']]);
})->with([
    'no content key' => [['id' => 'msg_1', 'type' => 'message']],
    'an empty content list without a stop reason' => [['content' => []]],
    'an empty content list that stopped at the token limit' => [['content' => [], 'stop_reason' => 'max_tokens']],
    'an empty content list that stopped for a tool' => [['content' => [], 'stop_reason' => 'tool_use']],
    'content that is not a list' => [['content' => 'Hi']],
])->throws(ModelResponseInvalid::class);

it('treats an empty content list that ended the turn as a final reply with empty text', function () {
    Http::fake(['*' => Http::response(['id' => 'msg_1', 'content' => [], 'stop_reason' => 'end_turn'])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);

    expect($reply->content)->toBe('')->and($reply->toolCalls)->toBe([]);
});

it('raises ModelResponseInvalid for a tool chat reply without content blocks', function () {
    Http::fake(['*' => Http::response(['id' => 'msg_1'])]);

    $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);
})->throws(ModelResponseInvalid::class);

it('lets the factory refuse an embeddings model on an anthropic provider record', function () {
    app()->bind(AnthropicDriver::class, fn () => new AnthropicDriver(app(HttpFactory::class), 30));
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), ['anthropic' => AnthropicDriver::class]));

    $realm = Realm::factory()->create();
    $embedder = ProviderModel::query()->create([
        'model_provider_id' => $this->provider->id,
        'name' => 'claude-embedder',
        'embeddings' => true,
        'dimensions' => 768,
    ]);
    RealmModelSetting::query()->create(['realm_id' => $realm->id, 'role' => ModelRole::Embeddings, 'provider_model_id' => $embedder->id]);

    app(ModelClientFactory::class)->embeddings($realm);
})->throws(ModelCapabilityMissing::class, 'embeddings');
