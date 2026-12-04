<?php

use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\Models\ModelProvider;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $provider = ModelProvider::query()->create([
        'name' => 'Ollama on the GPU box',
        'driver' => 'ollama',
        'base_url' => 'http://gpu-box:11434/',
        'enabled' => true,
        'data_location' => 'local',
    ]);

    $this->model = ProviderModel::query()->create([
        'model_provider_id' => $provider->id,
        'name' => 'nomic-embed-text',
        'embeddings' => true,
        'dimensions' => 3,
        'document_prefix' => 'search_document: ',
        'query_prefix' => 'search_query: ',
    ]);

    $this->driver = app(OllamaDriver::class);
});

it('can still build the real Ollama driver in the test suite', function () {
    expect($this->driver)->toBeInstanceOf(OllamaDriver::class);
});

it('posts the model and the document-prefixed inputs to /api/embed and returns one vector per input', function () {
    Http::fake(['gpu-box:11434/api/embed' => Http::response(['model' => 'nomic-embed-text', 'embeddings' => [[0.1, 0.2, 0.3], [1, 0, -1]]])]);

    $vectors = $this->driver->embed($this->model, ['first', 'second'], EmbeddingPurpose::Document);

    expect($vectors)->toBe([[0.1, 0.2, 0.3], [1.0, 0.0, -1.0]]);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'http://gpu-box:11434/api/embed'
        && $request->data() === ['model' => 'nomic-embed-text', 'input' => ['search_document: first', 'search_document: second']]);
});

it('applies the query prefix for a query', function () {
    Http::fake(['*' => Http::response(['embeddings' => [[0.1, 0.2, 0.3]]])]);

    $this->driver->embed($this->model, ['who plays cello'], EmbeddingPurpose::Query);

    Http::assertSent(fn (Request $request) => $request['input'] === ['search_query: who plays cello']);
});

it('sends the inputs unchanged when the model has no prefixes', function () {
    $this->model->update(['document_prefix' => null, 'query_prefix' => null]);
    Http::fake(['*' => Http::response(['embeddings' => [[0.1, 0.2, 0.3]]])]);

    $this->driver->embed($this->model, ['plain'], EmbeddingPurpose::Document);

    Http::assertSent(fn (Request $request) => $request['input'] === ['plain']);
});

it('raises ModelResponseInvalid when the response is not usable', function (array $body) {
    Http::fake(['*' => Http::response($body)]);

    $this->driver->embed($this->model, ['first', 'second'], EmbeddingPurpose::Document);
})->throws(ModelResponseInvalid::class)->with([
    'missing embeddings' => [['model' => 'nomic-embed-text']],
    'wrong count' => [['embeddings' => [[0.1, 0.2, 0.3]]]],
    'wrong dimension' => [['embeddings' => [[0.1, 0.2, 0.3], [0.1, 0.2]]]],
    'non-numeric value' => [['embeddings' => [[0.1, 0.2, 0.3], [0.1, 'x', 0.3]]]],
    'vector is not a list' => [['embeddings' => [[0.1, 0.2, 0.3], 'nope']]],
]);
