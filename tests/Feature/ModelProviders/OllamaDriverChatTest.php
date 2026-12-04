<?php

use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelCallFailed;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\Models\ProviderModel;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * A faked connection failure with the given cURL message.
 */
function failedConnection(string $message): Closure
{
    return fn (Request $request) => Create::rejectionFor(new ConnectException($message, $request->toPsrRequest()));
}

beforeEach(function () {
    $this->model = ProviderModel::query()->where('tool_calling', true)->sole();
    $this->driver = app(OllamaDriver::class);
    $this->messages = [
        ['role' => 'system', 'content' => 'Answer only from the notes.'],
        ['role' => 'user', 'content' => 'Who plays cello?'],
    ];
});

it('posts model, messages, stream false and think false to /api/chat and returns the message content', function () {
    Http::fake(['ollama:11434/api/chat' => Http::response([
        'model' => $this->model->name,
        'message' => ['role' => 'assistant', 'content' => 'Anna plays cello.'],
        'done' => true,
    ])]);

    expect($this->driver->chat($this->model, $this->messages))->toBe('Anna plays cello.');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === config('ithildin.ollama.base_url').'/api/chat'
        && $request->data() === [
            'model' => $this->model->name,
            'messages' => $this->messages,
            'stream' => false,
            'think' => false,
            'options' => ['num_ctx' => $this->model->context_size],
        ]);
});

it('sends the model context size as num_ctx', function () {
    $this->model->update(['context_size' => 4096]);
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Anna plays cello.']])]);

    $this->driver->chat($this->model, $this->messages);

    Http::assertSent(fn (Request $request) => $request['options'] === ['num_ctx' => 4096]);
});

it('sends no options when the model has no positive context size', function (?int $contextSize) {
    $this->model->update(['context_size' => $contextSize]);
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Anna plays cello.']])]);

    $this->driver->chat($this->model, $this->messages);

    Http::assertSent(fn (Request $request) => ! array_key_exists('options', $request->data()));
})->with(['null' => [null], 'zero' => [0], 'negative' => [-1]]);

it('sends the JSON schema as format with think false when one is given', function () {
    $schema = ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']], 'required' => ['answer']];
    Http::fake(['*' => Http::response(['message' => ['role' => 'assistant', 'content' => '{"answer":"Anna"}']])]);

    expect($this->driver->chat($this->model, $this->messages, $schema))->toBe('{"answer":"Anna"}');

    Http::assertSent(fn (Request $request) => $request['format'] === $schema && $request['stream'] === false && $request['think'] === false);
});

it('raises ModelTimeout when Ollama does not answer in time', function () {
    Http::fake(['*' => failedConnection('cURL error 28: Operation timed out after 120001 milliseconds')]);

    $this->driver->chat($this->model, $this->messages);
})->throws(ModelTimeout::class);

it('raises a ModelCallFailed that is no timeout when Ollama cannot be reached', function () {
    Http::fake(['*' => failedConnection('cURL error 7: Failed to connect to ollama port 11434: Connection refused')]);

    try {
        $this->driver->chat($this->model, $this->messages);
        $this->fail('No exception was thrown.');
    } catch (ModelCallFailed $exception) {
        expect($exception)->not->toBeInstanceOf(ModelTimeout::class)
            ->and($exception->getMessage())->toContain('Connection refused');
    }
});

it('raises ModelHttpError with the status for a non-2xx response', function (int $status) {
    Http::fake(['*' => Http::response(['error' => 'model "qwen3:4b" not found, try pulling it first'], $status)]);

    try {
        $this->driver->chat($this->model, $this->messages);
        $this->fail('No exception was thrown.');
    } catch (ModelHttpError $exception) {
        expect($exception->status)->toBe($status)
            ->and($exception->getMessage())->toContain((string) $status);
    }
})->with([404, 500, 503]);

it('raises ModelHttpError for embeddings too', function () {
    Http::fake(['*' => Http::response('', 500)]);

    app(OllamaDriver::class)->embed(ProviderModel::query()->where('embeddings', true)->sole(), ['text'], EmbeddingPurpose::Document);
})->throws(ModelHttpError::class);

it('raises ModelResponseInvalid when the reply holds no message content', function (mixed $body) {
    Http::fake(['*' => Http::response($body)]);

    $this->driver->chat($this->model, $this->messages);
})->throws(ModelResponseInvalid::class)->with([
    'no message' => [['done' => true]],
    'message without content' => [['message' => ['role' => 'assistant']]],
    'content is not a string' => [['message' => ['role' => 'assistant', 'content' => ['answer' => 'x']]]],
    'body is not JSON' => ['<html>bad gateway</html>'],
]);
