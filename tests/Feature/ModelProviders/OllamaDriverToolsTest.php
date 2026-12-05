<?php

use App\ModelProviders\ChatDriver;
use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\Exceptions\ModelAuthenticationFailed;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\ModelDriver;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolChatDriver;
use App\ModelProviders\ToolDefinition;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->model = ProviderModel::query()->where('tool_calling', true)->sole();
    $this->provider = $this->model->provider;
    $this->driver = app(OllamaDriver::class);
});

it('implements the connection check and every role interface', function () {
    expect($this->driver)->toBeInstanceOf(ModelDriver::class)
        ->toBeInstanceOf(EmbeddingsDriver::class)
        ->toBeInstanceOf(ChatDriver::class)
        ->toBeInstanceOf(ToolChatDriver::class);
});

it('checks the connection with GET /api/tags', function () {
    Http::fake(['ollama:11434/api/tags' => Http::response(['models' => []])]);

    $this->driver->check($this->provider);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->url() === config('ithildin.ollama.base_url').'/api/tags');
});

it('fails the connection check on an error status', function () {
    Http::fake(['*' => Http::response('down', 500)]);

    $this->driver->check(ModelProvider::query()->findOrFail($this->provider->id));
})->throws(ModelHttpError::class, 'HTTP 500');

/**
 * The find_entity tool as offered to the model.
 */
function findEntityTool(): ToolDefinition
{
    return new ToolDefinition('find_entity', 'Find an entity by name.', [
        'type' => 'object',
        'properties' => ['name' => ['type' => 'string']],
        'required' => ['name'],
    ]);
}

it('sends the tools in function format and maps two tool calls with generated ids', function () {
    Http::fake(['ollama:11434/api/chat' => Http::response([
        'message' => [
            'role' => 'assistant',
            'content' => '',
            'tool_calls' => [
                ['function' => ['name' => 'find_entity', 'arguments' => ['name' => 'Anna']]],
                ['function' => ['name' => 'find_entity', 'arguments' => ['name' => 'Ben']]],
            ],
        ],
    ])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('What do Anna and Ben share?')], [findEntityTool()]);

    expect($reply->content)->toBe('')
        ->and($reply->toolCalls)->toHaveCount(2)
        ->and($reply->toolCalls[0]->name)->toBe('find_entity')
        ->and($reply->toolCalls[0]->arguments)->toBe(['name' => 'Anna'])
        ->and($reply->toolCalls[1]->arguments)->toBe(['name' => 'Ben'])
        ->and($reply->toolCalls[0]->id)->not->toBe('')
        ->and($reply->toolCalls[0]->id)->not->toBe($reply->toolCalls[1]->id);

    Http::assertSent(fn (Request $request) => $request->url() === config('ithildin.ollama.base_url').'/api/chat'
        && $request->data() === [
            'model' => $this->model->name,
            'messages' => [['role' => 'user', 'content' => 'What do Anna and Ben share?']],
            'tools' => [[
                'type' => 'function',
                'function' => [
                    'name' => 'find_entity',
                    'description' => 'Find an entity by name.',
                    'parameters' => findEntityTool()->parameters,
                ],
            ]],
            'stream' => false,
            'think' => false,
            'options' => ['num_ctx' => $this->model->context_size],
        ]);
});

it('returns a reply with only content and no tool calls', function () {
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Both like jazz.']])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], [findEntityTool()]);

    expect($reply->content)->toBe('Both like jazz.')
        ->and($reply->toolCalls)->toBe([])
        ->and($reply->hasToolCalls())->toBeFalse();
});

it('keeps a call id the model sends', function () {
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
        ['id' => 'call_7', 'function' => ['name' => 'find_entity', 'arguments' => ['name' => 'Anna']]],
    ]]])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], [findEntityTool()]);

    expect($reply->toolCalls[0]->id)->toBe('call_7');
});

it('maps system, assistant tool calls and tool results back into the request', function () {
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Anna is a cellist.']])]);

    $this->driver->chatWithTools($this->model, [
        ChatMessage::system('You answer from the graph.'),
        ChatMessage::user('Who is Anna?'),
        ChatMessage::assistant('', [new ToolCall('call_1', 'find_entity', ['name' => 'Anna'])]),
        ChatMessage::toolResult('call_1', 'find_entity', '{"nodes":[{"id":"n1","name":"Anna"}]}'),
    ], [findEntityTool()]);

    Http::assertSent(fn (Request $request) => $request->data()['messages'] === [
        ['role' => 'system', 'content' => 'You answer from the graph.'],
        ['role' => 'user', 'content' => 'Who is Anna?'],
        ['role' => 'assistant', 'content' => '', 'tool_calls' => [
            ['function' => ['name' => 'find_entity', 'arguments' => ['name' => 'Anna']]],
        ]],
        ['role' => 'tool', 'content' => '{"nodes":[{"id":"n1","name":"Anna"}]}', 'tool_name' => 'find_entity'],
    ]);
});

it('sends an empty argument list of a tool call as a JSON object', function () {
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Done.']])]);

    $this->driver->chatWithTools($this->model, [
        ChatMessage::assistant('', [new ToolCall('call_1', 'list_everything', [])]),
    ], []);

    Http::assertSent(fn (Request $request) => str_contains($request->body(), '"arguments":{}')
        && ! str_contains($request->body(), '"tools"'));
});

it('refuses a malformed tool call', function (mixed $toolCalls) {
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => $toolCalls]])]);

    $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], [findEntityTool()]);
})->with([
    'arguments as a string' => [[['function' => ['name' => 'find_entity', 'arguments' => '{"name":"Anna"}']]]],
    'arguments as a list' => [[['function' => ['name' => 'find_entity', 'arguments' => ['Anna', 'Ben']]]]],
    'arguments as a number' => [[['function' => ['name' => 'find_entity', 'arguments' => 3]]]],
    'no function name' => [[['function' => ['arguments' => ['name' => 'Anna']]]]],
    'an empty function name' => [[['function' => ['name' => '', 'arguments' => ['name' => 'Anna']]]]],
    'no function' => [[['id' => 'call_1']]],
    'a call that is not an object' => [['find_entity']],
    'tool calls that are not a list' => ['find_entity'],
])->throws(ModelResponseInvalid::class);

it('reads a tool call without arguments as an empty argument object', function () {
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
        ['function' => ['name' => 'list_everything']],
        ['function' => ['name' => 'list_everything', 'arguments' => []]],
    ]]])]);

    $reply = $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []);

    expect($reply->toolCalls[0]->arguments)->toBe([])
        ->and($reply->toolCalls[1]->arguments)->toBe([]);
});

/**
 * Every request path of the Ollama driver, as a call on the driver.
 *
 * @return array<string, array{Closure(OllamaDriver, ProviderModel): mixed}>
 */
function ollamaPaths(): array
{
    return [
        'check' => [fn (OllamaDriver $driver, ProviderModel $model) => $driver->check($model->provider)],
        'embed' => [fn (OllamaDriver $driver, ProviderModel $model) => $driver->embed($model, ['text'], EmbeddingPurpose::Document)],
        'chat' => [fn (OllamaDriver $driver, ProviderModel $model) => $driver->chat($model, [['role' => 'user', 'content' => 'Hi']])],
        'chatWithTools' => [fn (OllamaDriver $driver, ProviderModel $model) => $driver->chatWithTools($model, [ChatMessage::user('Hi')], [findEntityTool()])],
    ];
}

it('raises ModelAuthenticationFailed, a ModelHttpError, for 401 and 403 on every path', function (Closure $call) {
    Http::fake(['*' => Http::sequence()->push('unauthorized', 401)->push('forbidden', 403)]);

    foreach ([401, 403] as $status) {
        try {
            $call($this->driver, $this->model);
            $this->fail("HTTP {$status} did not throw.");
        } catch (ModelAuthenticationFailed $failure) {
            expect($failure)->toBeInstanceOf(ModelHttpError::class)
                ->and($failure->status)->toBe($status);
        }
    }
})->with(ollamaPaths());

it('keeps other error statuses a plain ModelHttpError', function () {
    Http::fake(['*' => Http::response('busy', 429)]);

    expect(fn () => $this->driver->chatWithTools($this->model, [ChatMessage::user('Hi')], []))
        ->toThrow(fn (ModelHttpError $failure) => expect($failure)->not->toBeInstanceOf(ModelAuthenticationFailed::class)
            ->and($failure->status)->toBe(429));
});

it('raises ModelTimeout on a timeout on every path', function (Closure $call) {
    Http::fake(['*' => fn (Request $request) => Create::rejectionFor(
        new ConnectException('cURL error 28: Operation timed out', $request->toPsrRequest()),
    )]);

    $call($this->driver, $this->model);
})->with(ollamaPaths())->throws(ModelTimeout::class);
