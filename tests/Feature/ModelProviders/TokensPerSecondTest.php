<?php

use App\ModelProviders\DriverRegistry;
use App\ModelProviders\Drivers\OllamaDriver;
use App\ModelProviders\Drivers\OpenAiCompatibleDriver;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\ModelRole;
use App\ModelProviders\TokensPerSecond;
use App\ModelProviders\TokensPerSecondRefused;
use App\Models\ModelProvider;
use App\Models\ModelRoleDefault;
use App\Models\ProviderCheck;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * A /api/chat reply that generated the tokens in the given nanoseconds.
 */
function timedChatReply(int $evalCount, int $evalDuration): array
{
    return [
        'message' => ['role' => 'assistant', 'content' => 'Moonlight on the river.'],
        'done' => true,
        'eval_count' => $evalCount,
        'eval_duration' => $evalDuration,
    ];
}

beforeEach(function () {
    app()->instance(DriverRegistry::class, new DriverRegistry(app(), [
        'ollama' => OllamaDriver::class,
        'openai_compatible' => OpenAiCompatibleDriver::class,
    ]));
    $this->queryModel = ModelRoleDefault::query()->where('role', ModelRole::Query)->sole()->providerModel;
});

it('lets the Ollama driver compute tokens per second from eval_count and eval_duration', function () {
    Http::fake(['ollama:11434/api/chat' => Http::response(timedChatReply(120, 2_000_000_000))]);

    expect(app(OllamaDriver::class)->measure($this->queryModel, 'Write a line.'))->toBe(60.0);

    Http::assertSent(fn (Request $request) => $request->url() === config('ithildin.ollama.base_url').'/api/chat'
        && $request['model'] === $this->queryModel->name
        && $request['messages'] === [['role' => 'user', 'content' => 'Write a line.']]
        && $request['stream'] === false);
});

it('refuses a measurement reply without timing', function () {
    Http::fake(['ollama:11434/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Hi']])]);

    app(OllamaDriver::class)->measure($this->queryModel, 'Write a line.');
})->throws(ModelResponseInvalid::class);

it('measures the local query model and records the result', function () {
    Http::fake(['ollama:11434/api/chat' => Http::response(timedChatReply(90, 3_000_000_000))]);

    $check = app(TokensPerSecond::class)->measure();

    expect($check->kind)->toBe(ProviderCheck::KIND_TOKENS_PER_SECOND)
        ->and($check->succeeded)->toBeTrue()
        ->and($check->tokens_per_second)->toBe(30.0)
        ->and($check->model_provider_id)->toBe($this->queryModel->model_provider_id)
        ->and($check->provider_model_id)->toBe($this->queryModel->id)
        ->and($check->message)->toBe('30.0 tokens per second on "'.$this->queryModel->name.'".')
        ->and(ProviderCheck::query()->count())->toBe(1);

    Http::assertSent(fn (Request $request) => $request['messages'][0]['content'] === TokensPerSecond::PROMPT);
});

it('records a failed measurement without a rate', function () {
    Http::fake(['ollama:11434/api/chat' => Http::response('model not loaded', 500)]);

    $check = app(TokensPerSecond::class)->measure();

    expect($check->succeeded)->toBeFalse()
        ->and($check->tokens_per_second)->toBeNull()
        ->and($check->message)->toContain('HTTP 500');
});

it('refuses to measure when the query model is not on a local provider', function () {
    $provider = ModelProvider::query()->create([
        'name' => 'Remote',
        'driver' => 'openai_compatible',
        'base_url' => 'https://remote.example/v1',
        'enabled' => true,
        'data_location' => 'eu',
    ]);
    $remote = ProviderModel::query()->create(['model_provider_id' => $provider->id, 'name' => 'remote-chat', 'tool_calling' => true]);
    DB::table('model_role_defaults')->where('role', 'query')->update(['provider_model_id' => $remote->id]);

    expect(fn () => app(TokensPerSecond::class)->measure())->toThrow(TokensPerSecondRefused::class);

    Http::assertNothingSent();
    expect(ProviderCheck::query()->count())->toBe(0);
});

it('refuses a local provider that does not run on the Ollama driver', function () {
    DB::table('model_providers')->where('id', $this->queryModel->model_provider_id)->update(['driver' => 'openai_compatible']);

    app(TokensPerSecond::class)->measure();
})->throws(TokensPerSecondRefused::class);
