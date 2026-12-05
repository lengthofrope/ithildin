<?php

use App\Graph\GraphSchema;
use App\Extraction\EmbedEntityNames;
use App\ModelProviders\ModelRole;
use App\ModelProviders\ToolCall;
use App\Models\EvalAnswer;
use App\Models\EvalRun;
use App\Models\ModelRoleDefault;
use App\Models\User;
use App\Notes\EmbedNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    Storage::fake('local');
    Queue::fake([EmbedNote::class, EmbedEntityNames::class]);
    config()->set('ithildin.retrieval.top_k', 5);
    config()->set('ithildin.retrieval.min_similarity', -1.0);
    User::factory()->globalAdmin()->create();
});

/**
 * Script the agent: the first question (shared taste) searches the notes and looks up entities, every other question answers at once.
 */
function scriptAgentEval(): void
{
    $count = count(json_decode(file_get_contents(base_path('evals/questions.json')), true));
    $fake = test()->fakeModels()
        ->replyWithToolCalls(new ToolCall('c1', 'find_entity', ['name' => 'Mara']))
        ->replyWithToolCalls(new ToolCall('c2', 'common_neighbors', ['a' => 'x', 'b' => 'y']))
        ->replyWithToolCalls(new ToolCall('c3', 'search_notes', ['query' => 'series Mara likes']))
        ->replyWithToolCalls(new ToolCall('c4', 'answer', ['answer' => 'Some series.']));

    for ($i = 1; $i < $count; $i++) {
        $fake->replyWithToolCalls(new ToolCall("a{$i}", 'answer', ['answer' => 'Not known.']));
    }
}

it('asks every question through the agent by default and stores the mode', function () {
    scriptAgentEval();

    $this->artisan('ithildin:eval')->assertSuccessful();

    $run = EvalRun::sole();
    expect($run->mode)->toBe('agent')
        ->and($run->answers()->where('mode_used', 'agent')->count())->toBe(30)
        ->and($run->answers()->whereNotNull('error')->count())->toBe(0);
});

it('stores the tool log of an answer and takes the retrieved notes from its search_notes calls', function () {
    scriptAgentEval();

    $this->artisan('ithildin:eval')->assertSuccessful();

    $answer = EvalAnswer::where('question_id', 'q01')->sole();
    expect(array_column($answer->tool_calls, 'name'))->toBe(['find_entity', 'common_neighbors', 'search_notes'])
        ->and($answer->tool_calls[0]['arguments'])->toBe(['name' => 'Mara'])
        ->and($answer->tool_calls[2]['notes'])->toBeGreaterThan(0)
        ->and($answer->retrieved_note_ids)->toHaveCount($answer->tool_calls[2]['notes'])
        ->and($answer->recall)->not->toBeNull()
        ->and($answer->fallback_reason)->toBeNull()
        ->and(EvalAnswer::where('question_id', 'q02')->sole()->retrieved_note_ids)->toBe([]);
});

it('records that the fallback answered and why when the query model cannot call tools', function () {
    $count = count(json_decode(file_get_contents(base_path('evals/questions.json')), true));
    ModelRoleDefault::where('role', ModelRole::Query)->firstOrFail()->providerModel->update(['tool_calling' => false]);
    $this->fakeModels()->replyWith(...array_fill(0, $count, json_encode(['answer' => 'Not known.', 'cited_note_ids' => [], 'cited_node_ids' => []])));

    $this->artisan('ithildin:eval')->assertSuccessful();

    $answer = EvalAnswer::where('question_id', 'q01')->sole();
    expect($answer->mode_used)->toBe('fallback')
        ->and($answer->fallback_reason)->toBe('no_tool_calling')
        ->and(array_column($answer->tool_calls, 'name'))->toContain('search_notes')
        ->and($answer->retrieved_note_ids)->not->toBe([]);
});

it('asks through RAG with --rag and stores mode rag without a tool log', function () {
    $count = count(json_decode(file_get_contents(base_path('evals/questions.json')), true));
    $this->fakeModels()->replyWith(...array_fill(0, $count, json_encode(['answer' => 'Not known.', 'cited_note_ids' => []])));

    $this->artisan('ithildin:eval', ['--rag' => true])->assertSuccessful();

    $run = EvalRun::sole();
    expect($run->mode)->toBe('rag')
        ->and($run->answers()->where('mode_used', 'rag')->count())->toBe(30)
        ->and(EvalAnswer::whereNotNull('tool_calls')->exists())->toBeFalse();
});
