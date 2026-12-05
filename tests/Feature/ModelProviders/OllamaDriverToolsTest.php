<?php

use App\ModelProviders\ChatDriver;
use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\ModelDriver;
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
        ->toBeInstanceOf(ChatDriver::class);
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
