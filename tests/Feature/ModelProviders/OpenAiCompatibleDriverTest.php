<?php

use App\ModelProviders\ChatDriver;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\DataLocation;
use App\ModelProviders\Drivers\OpenAiCompatibleDriver;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\Exceptions\ModelAuthenticationFailed;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolChatDriver;
use App\ModelProviders\ToolDefinition;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->provider = ModelProvider::query()->create([
        'name' => 'OpenRouter EU test',
        'driver' => 'openai_compatible',
        'base_url' => 'https://eu.openrouter.ai/api/v1/',
        'api_key' => 'sk-secret-key',
        'enabled' => true,
        'data_location' => DataLocation::Eu,
    ]);
    $this->model = $this->provider->models()->create([
        'name' => 'vendor/chat-model',
        'embeddings' => true,
        'dimensions' => 3,
        'structured_output' => true,
        'tool_calling' => true,
        'document_prefix' => 'doc: ',
        'query_prefix' => 'query: ',
    ]);
    $this->driver = new OpenAiCompatibleDriver(app(HttpFactory::class), 30);
});

it('implements the connection check and every role interface', function () {
    expect($this->driver)->toBeInstanceOf(EmbeddingsDriver::class)
        ->toBeInstanceOf(ChatDriver::class)
        ->toBeInstanceOf(ToolChatDriver::class);
});

it('checks the connection with GET /models and a bearer key', function () {
    Http::fake(['*' => Http::response(['data' => []])]);

    $this->driver->check($this->provider);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === 'https://eu.openrouter.ai/api/v1/models'
        && $request->header('Authorization') === ['Bearer sk-secret-key']);
});

it('embeds with the purpose prefix and returns floats', function () {
    Http::fake(['*' => Http::response(['data' => [
        ['index' => 0, 'embedding' => [1, 0, 0]],
        ['index' => 1, 'embedding' => [0, 1, 0]],
    ]])]);

    $vectors = $this->driver->embed($this->model, ['a', 'b'], EmbeddingPurpose::Document);

    expect($vectors)->toBe([[1.0, 0.0, 0.0], [0.0, 1.0, 0.0]]);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://eu.openrouter.ai/api/v1/embeddings'
        && $request['model'] === 'vendor/chat-model'
        && $request['input'] === ['doc: a', 'doc: b']);
});

it('uses the query prefix for queries and restores the input order by index', function () {
    Http::fake(['*' => Http::response(['data' => [
        ['index' => 1, 'embedding' => [0, 1, 0]],
        ['index' => 0, 'embedding' => [1, 0, 0]],
    ]])]);

    $vectors = $this->driver->embed($this->model, ['a', 'b'], EmbeddingPurpose::Query);

    expect($vectors)->toBe([[1.0, 0.0, 0.0], [0.0, 1.0, 0.0]]);
    Http::assertSent(fn (Request $request) => $request['input'] === ['query: a', 'query: b']);
});

it('rejects a wrong embedding count or dimension', function (array $data) {
    Http::fake(['*' => Http::response(['data' => $data])]);

    $this->driver->embed($this->model, ['a', 'b'], EmbeddingPurpose::Document);
})->with([
    'too few' => [[['index' => 0, 'embedding' => [1, 0, 0]]]],
    'wrong dimension' => [[['index' => 0, 'embedding' => [1, 0]], ['index' => 1, 'embedding' => [1, 0, 0]]]],
    'non numeric' => [[['index' => 0, 'embedding' => [1, 'x', 0]], ['index' => 1, 'embedding' => [1, 0, 0]]]],
])->throws(ModelResponseInvalid::class);

it('posts chat completions and returns the first message content', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello']]]])]);

    $content = $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']]);

    expect($content)->toBe('Hello');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://eu.openrouter.ai/api/v1/chat/completions'
        && $request['model'] === 'vendor/chat-model'
        && $request['messages'] === [['role' => 'user', 'content' => 'Hi']]
        && ! isset($request['response_format']));
});

it('sends the format as a non-strict json_schema response format', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"a":1}']]]])]);
    $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']];

    $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']], $schema);

    Http::assertSent(fn (Request $request) => $request['response_format']['type'] === 'json_schema'
        && $request['response_format']['json_schema']['strict'] === false
        && $request['response_format']['json_schema']['schema'] === $schema
        && is_string($request['response_format']['json_schema']['name']));
});

it('maps tools, tool calls and tool results', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => [
        'role' => 'assistant',
        'content' => null,
        'tool_calls' => [
            ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'find_entity', 'arguments' => '{"name":"Anna"}']],
            ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'find_entity', 'arguments' => '{}']],
        ],
    ]]]])]);
    $tool = new ToolDefinition('find_entity', 'Find an entity.', ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]);
    $earlier = new ToolCall('call_0', 'find_entity', ['name' => 'Zed']);

    $reply = $this->driver->chatWithTools($this->model, [
        ChatMessage::system('Be brief.'),
        ChatMessage::user('Who?'),
        ChatMessage::assistant('', [$earlier]),
        ChatMessage::toolResult('call_0', 'find_entity', '{"nodes":[]}'),
    ], [$tool]);

    expect($reply->content)->toBe('')
        ->and($reply->toolCalls)->toHaveCount(2)
        ->and($reply->toolCalls[0])->toEqual(new ToolCall('call_1', 'find_entity', ['name' => 'Anna']))
        ->and($reply->toolCalls[1]->arguments)->toBe([]);

    Http::assertSent(function (Request $request) {
        $messages = $request['messages'];

        return $request['tools'] === [[
            'type' => 'function',
            'function' => ['name' => 'find_entity', 'description' => 'Find an entity.', 'parameters' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]],
        ]]
            && $messages[0] === ['role' => 'system', 'content' => 'Be brief.']
            && $messages[2]['role'] === 'assistant'
            && $messages[2]['tool_calls'][0] === ['id' => 'call_0', 'type' => 'function', 'function' => ['name' => 'find_entity', 'arguments' => '{"name":"Zed"}']]
            && $messages[3] === ['role' => 'tool', 'tool_call_id' => 'call_0', 'content' => '{"nodes":[]}'];
    });
});

it('returns a content-only tool chat reply and omits an empty tool list', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Done']]]])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);

    expect($reply->content)->toBe('Done')->and($reply->hasToolCalls())->toBeFalse();
    Http::assertSent(fn (Request $request) => ! isset($request['tools']));
});

it('sends empty tool call arguments as an empty JSON object', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ok']]]])]);

    $this->driver->chatWithTools($this->model, [
        ChatMessage::assistant('', [new ToolCall('c1', 'find_entity', [])]),
    ], []);

    Http::assertSent(fn (Request $request) => str_contains($request->body(), '"arguments":"{}"'));
});

it('rejects tool call arguments that are not a JSON object', function (mixed $arguments) {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => null, 'tool_calls' => [
        ['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'find_entity', 'arguments' => $arguments]],
    ]]]]])]);

    $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);
})->with([
    'broken json' => ['{"name":'],
    'a list' => ['[1,2]'],
    'a number' => ['5'],
    'not a string' => [['name' => 'x']],
])->throws(ModelResponseInvalid::class);

it('rejects a tool call without a function name', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => null, 'tool_calls' => [
        ['id' => 'c1', 'type' => 'function', 'function' => ['arguments' => '{}']],
    ]]]]])]);

    $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);
})->throws(ModelResponseInvalid::class);

/**
 * Every driver path as a closure over the driver, the provider and the model.
 *
 * @return array<string, array{Closure}>
 */
function openAiPaths(): array
{
    return [
        'check' => [fn ($driver, $provider, $model) => $driver->check($provider)],
        'embed' => [fn ($driver, $provider, $model) => $driver->embed($model, ['a'], EmbeddingPurpose::Document)],
        'chat' => [fn ($driver, $provider, $model) => $driver->chat($model, [['role' => 'user', 'content' => 'Hi']])],
        'chatWithTools' => [fn ($driver, $provider, $model) => $driver->chatWithTools($model, [ChatMessage::user('Hi')], [])],
    ];
}

it('raises ModelAuthenticationFailed on 401 and 403 on every path', function (Closure $call, int $status) {
    Http::fake(['*' => Http::response('{"error":"bad key"}', $status)]);

    $call($this->driver, $this->provider, $this->model);
})->with(openAiPaths())->with([401, 403])->throws(ModelAuthenticationFailed::class);

it('raises ModelHttpError with the status on 429 and 5xx', function (int $status) {
    Http::fake(['*' => Http::response('nope', $status)]);

    try {
        $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']]);
    } catch (ModelHttpError $error) {
        expect($error)->not->toBeInstanceOf(ModelAuthenticationFailed::class)->and($error->status)->toBe($status);

        return;
    }

    $this->fail('No ModelHttpError was raised.');
})->with([429, 500, 503]);

it('raises ModelTimeout on a cURL timeout on every path', function (Closure $call) {
    Http::fake(['*' => fn (Request $request) => Create::rejectionFor(
        new ConnectException('cURL error 28: Operation timed out', $request->toPsrRequest()),
    )]);

    $call($this->driver, $this->provider, $this->model);
})->with(openAiPaths())->throws(ModelTimeout::class);

it('raises ModelResponseInvalid on a body without choices', function () {
    Http::fake(['*' => Http::response(['id' => 'x'])]);

    $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']]);
})->throws(ModelResponseInvalid::class);

it('never sends the key in the URL or the body', function () {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'ok']]], 'data' => [['index' => 0, 'embedding' => [1, 0, 0]]]])]);

    $this->driver->check($this->provider);
    $this->driver->embed($this->model, ['a'], EmbeddingPurpose::Document);
    $this->driver->chat($this->model, [['role' => 'user', 'content' => 'Hi']], ['type' => 'object']);
    $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);

    Http::assertSentCount(4);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'sk-secret-key')
        || str_contains($request->body(), 'sk-secret-key'));
});
