<?php

use App\ModelProviders\ChatDriver;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\DriverRegistry;
use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\EmbeddingsDriver;
use App\ModelProviders\Exceptions\ModelNotConfigured;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolChatDriver;
use App\ModelProviders\ToolDefinition;
use App\Models\ProviderModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeModelDriver;

uses(RefreshDatabase::class);

/**
 * The seeded embeddings model.
 */
function seededEmbeddingsModel(): ProviderModel
{
    return ProviderModel::query()->where('embeddings', true)->sole();
}

it('resolves every registered driver to the fake driver in the test suite', function () {
    $registry = app(DriverRegistry::class);

    expect($registry->names())->toContain('ollama');

    foreach ($registry->names() as $name) {
        expect($registry->driver($name))->toBe($this->fakeModels());
    }
});

it('refuses a driver name nobody registered', function () {
    app(DriverRegistry::class)->driver('voyage');
})->throws(ModelNotConfigured::class, 'voyage');

it('returns deterministic embeddings of the model dimension', function () {
    $model = seededEmbeddingsModel();
    $fake = $this->fakeModels();

    [$first, $second, $other] = $fake->embed($model, ['Anna plays cello', 'Anna plays cello', 'The garden needs water'], EmbeddingPurpose::Document);

    expect($first)->toHaveCount($model->dimensions)
        ->and($first)->toBe($second)
        ->and($first)->not->toBe($other)
        ->and($fake->embed($model, ['Anna plays cello'], EmbeddingPurpose::Query)[0])->toBe($first);
});

it('gives texts that share words a higher similarity than unrelated texts', function () {
    $model = seededEmbeddingsModel();
    [$question, $related, $unrelated] = $this->fakeModels()->embed(
        $model,
        ['who plays the cello', 'Anna plays the cello on Sundays', 'buy potatoes tomorrow'],
        EmbeddingPurpose::Document,
    );

    $dot = fn (array $a, array $b) => array_sum(array_map(fn ($x, $y) => $x * $y, $a, $b));

    expect($dot($question, $related))->toBeGreaterThan($dot($question, $unrelated));
});

it('answers chat requests with the scripted replies in order and records them', function () {
    $model = ProviderModel::query()->where('tool_calling', true)->sole();
    $fake = $this->fakeModels()->replyWith('first', 'second');

    $messages = [['role' => 'user', 'content' => 'hello']];

    expect($fake->chat($model, $messages))->toBe('first')
        ->and($fake->chat($model, $messages, ['type' => 'object']))->toBe('second')
        ->and($fake->chatRequests())->toHaveCount(2)
        ->and($fake->chatRequests()[1]['format'])->toBe(['type' => 'object']);
});

it('throws a scripted failure for chat and for embeddings', function () {
    $fake = $this->fakeModels()->failWith(new ModelTimeout('slow'));

    expect(fn () => $fake->chat(ProviderModel::query()->where('tool_calling', true)->sole(), []))->toThrow(ModelTimeout::class);

    $fake->failEmbeddingsWith(new ModelTimeout('slow embeddings'));

    expect(fn () => $fake->embed(seededEmbeddingsModel(), ['text'], EmbeddingPurpose::Document))->toThrow(ModelTimeout::class, 'slow embeddings');
});

it('fails the test on a chat request without a scripted reply', function () {
    $this->fakeModels()->chat(ProviderModel::query()->where('tool_calling', true)->sole(), []);
})->throws(LogicException::class);

it('fails the test on a stray HTTP request', function () {
    Http::get('http://ollama:11434/api/tags');
})->throws(StrayRequestException::class);

it('implements every driver role interface', function () {
    expect($this->fakeModels())->toBeInstanceOf(EmbeddingsDriver::class)
        ->toBeInstanceOf(ChatDriver::class)
        ->toBeInstanceOf(ToolChatDriver::class);
});

it('scripts tool-call replies and records the tools and messages it received', function () {
    $model = ProviderModel::query()->where('tool_calling', true)->sole();
    $call = new ToolCall('call_1', 'find_entity', ['name' => 'Anna']);
    $tool = new ToolDefinition('find_entity', 'Find an entity.', ['type' => 'object']);
    $fake = $this->fakeModels()->replyWithToolCalls($call)->replyWith('Anna plays cello.');

    $first = $fake->chatWithTools($model, [ChatMessage::user('Who is Anna?')], [$tool]);
    $messages = [ChatMessage::user('Who is Anna?'), ChatMessage::assistant('', [$call]), ChatMessage::toolResult('call_1', 'find_entity', '{}')];
    $second = $fake->chatWithTools($model, $messages, [$tool]);

    expect($first->toolCalls)->toBe([$call])
        ->and($first->content)->toBe('')
        ->and($second->content)->toBe('Anna plays cello.')
        ->and($second->toolCalls)->toBe([])
        ->and($fake->toolChatRequests())->toHaveCount(2)
        ->and($fake->toolChatRequests()[0]['tools'])->toBe([$tool])
        ->and($fake->toolChatRequests()[1]['messages'])->toBe($messages)
        ->and($fake->toolChatRequests()[1]['model'])->toBe($model->name);
});

it('throws the scripted failure for tool chat', function () {
    $fake = $this->fakeModels()->failWith(new ModelTimeout('slow'));

    $fake->chatWithTools(ProviderModel::query()->where('tool_calling', true)->sole(), [], []);
})->throws(ModelTimeout::class);

it('fails the test when a plain chat call meets a scripted tool-call reply', function () {
    $fake = $this->fakeModels()->replyWithToolCalls(new ToolCall('call_1', 'find_entity', []));

    $fake->chat(ProviderModel::query()->where('tool_calling', true)->sole(), []);
})->throws(LogicException::class);
