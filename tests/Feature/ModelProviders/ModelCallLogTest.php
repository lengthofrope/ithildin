<?php

use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\ModelCall;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->factory = app(ModelClientFactory::class);
});

it('logs one successful row per embeddings call with realm, role, provider, model and duration', function () {
    $client = $this->factory->embeddings($this->realm);

    $client->embedDocuments(['first', 'second']);
    $client->embedQuery('question');

    $calls = ModelCall::query()->orderBy('id')->get();

    expect($calls)->toHaveCount(2)
        ->and($calls->pluck('operation')->all())->toBe(['embed', 'embed']);

    $call = $calls->first();

    expect($call->realm_id)->toBe($this->realm->id)
        ->and($call->role)->toBe(ModelRole::Embeddings)
        ->and($call->provider_model_id)->toBe($client->model()->id)
        ->and($call->model_provider_id)->toBe($client->model()->model_provider_id)
        ->and($call->succeeded)->toBeTrue()
        ->and($call->duration_ms)->toBeGreaterThanOrEqual(0)
        ->and($call->error_class)->toBeNull()
        ->and($call->error_message)->toBeNull()
        ->and($call->created_at)->not->toBeNull();
});

it('logs one successful row per chat call with its role', function () {
    $this->fakeModels()->replyWith('one', 'two');

    $this->factory->chat(ModelRole::Query, $this->realm)->chat([['role' => 'user', 'content' => 'hi']]);
    $this->factory->chat(ModelRole::Extraction, $this->realm)->chat([['role' => 'user', 'content' => 'hi']]);

    expect(ModelCall::query()->orderBy('id')->get()->map(fn (ModelCall $call) => [$call->role, $call->operation, $call->succeeded])->all())
        ->toBe([[ModelRole::Query, 'chat', true], [ModelRole::Extraction, 'chat', true]]);
});

it('logs a failed chat call with the error and rethrows the same exception', function () {
    $failure = new ModelTimeout('Ollama did not answer within 120 seconds.');
    $this->fakeModels()->failWith($failure);

    try {
        $this->factory->chat(ModelRole::Query, $this->realm)->chat([['role' => 'user', 'content' => 'hi']]);
        $this->fail('No exception was thrown.');
    } catch (ModelTimeout $exception) {
        expect($exception)->toBe($failure);
    }

    $call = ModelCall::query()->sole();

    expect($call->succeeded)->toBeFalse()
        ->and($call->role)->toBe(ModelRole::Query)
        ->and($call->error_class)->toBe(ModelTimeout::class)
        ->and($call->error_message)->toBe('Ollama did not answer within 120 seconds.');
});

it('logs a failed embeddings call and rethrows it unchanged', function () {
    $failure = new ModelResponseInvalid('wrong dimension');
    $this->fakeModels()->failEmbeddingsWith($failure);

    expect(fn () => $this->factory->embeddings($this->realm)->embedQuery('question'))->toThrow($failure);

    expect(ModelCall::query()->sole())
        ->succeeded->toBeFalse()
        ->error_class->toBe(ModelResponseInvalid::class)
        ->error_message->toBe('wrong dimension');
});

it('embeds an empty list of documents without calling or logging the model', function () {
    expect($this->factory->embeddings($this->realm)->embedDocuments([]))->toBe([])
        ->and($this->fakeModels()->embedRequests())->toBe([])
        ->and(ModelCall::query()->count())->toBe(0);
});
