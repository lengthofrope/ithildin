<?php

use App\Graph\GraphSchema;
use App\ModelProviders\ChatClient;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Querying\Citation;
use App\Querying\FallbackPipeline;
use App\Querying\FallbackReason;
use App\Querying\QueryAnswer;
use App\Querying\ToolContext;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use App\Retrieval\CouldNotAnswer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';
require_once __DIR__.'/../../Fixtures/querying/agent.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.1, 'fallback_context_size' => 8192]);
    $this->realm = Realm::factory()->create(['name' => 'Music']);
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    $this->context = new ToolContext($this->member, $this->realm);
});

/**
 * An embedded shared note of the member with facts written from it: Bas and Eva both like Portishead, Bas owns Dummy.
 */
function fallbackScene(): Note
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => 'Bas and Eva both like Portishead.']);
    app(NoteEmbedder::class)->embed($note);
    queryingWrite($note, [
        'p-bas' => ['Person', 'Bas'],
        'p-eva' => ['Person', 'Eva'],
        'a-ph' => ['Artist', 'Portishead'],
        'w-dummy' => ['Work', 'Dummy'],
    ], [['LIKES', 'p-bas', 'a-ph'], ['LIKES', 'p-eva', 'a-ph'], ['OWNS', 'p-bas', 'w-dummy']]);

    return $note;
}

/**
 * The query client of the test realm.
 */
function fallbackClient(): ChatClient
{
    return app(ModelClientFactory::class)->chat(ModelRole::Query, test()->realm);
}

/**
 * Run the fallback for the member's question.
 */
function fallbackAnswer(string $question, FallbackReason $reason = FallbackReason::StepLimit): QueryAnswer
{
    return app(FallbackPipeline::class)->answer(test()->context, fallbackClient(), $question, $reason);
}

it('runs search_notes, find_entity on the words of the question and get_neighbors for the entities found', function () {
    fallbackScene();
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Portishead.', 'cited_node_ids' => [], 'cited_edge_ids' => [], 'cited_note_ids' => []]));

    $answer = fallbackAnswer('What do Bas and Eva like?');

    $calls = array_map(fn (array $entry): string => $entry['name'].' '.json_encode($entry['arguments']), $answer->toolLog);
    expect($calls)->toBe([
        'search_notes {"query":"What do Bas and Eva like?"}',
        'find_entity {"name":"what"}',
        'find_entity {"name":"bas"}',
        'find_entity {"name":"and"}',
        'find_entity {"name":"eva"}',
        'find_entity {"name":"like"}',
        'get_neighbors {"id":"p-bas"}',
        'get_neighbors {"id":"p-eva"}',
    ])
        ->and($answer->mode)->toBe(QueryAnswer::MODE_FALLBACK)
        ->and($answer->fallbackReason)->toBe(FallbackReason::StepLimit)
        ->and($answer->text)->toBe('Portishead.');
});

it('runs get_neighbors for at most the top three entities, the ones most words matched first', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->member->id, 'text' => 'Friends.']);
    queryingWrite($note, [
        'p-ann' => ['Person', 'Ann'], 'p-bob' => ['Person', 'Bob'], 'p-cid' => ['Person', 'Cid'], 'p-dee' => ['Person', 'Dee Ann'],
    ], [['SIBLING_OF', 'p-ann', 'p-bob'], ['SIBLING_OF', 'p-cid', 'p-dee']]);
    $this->fakeModels()->replyWith(json_encode(['answer' => 'They are siblings.']));

    $answer = fallbackAnswer('Bob Cid Dee Ann');

    $neighbours = array_values(array_filter($answer->toolLog, fn (array $entry): bool => $entry['name'] === 'get_neighbors'));
    expect(array_map(fn (array $entry): string => $entry['arguments']['id'], $neighbours))->toBe(['p-dee', 'p-bob', 'p-cid']);
});

it('sends the found notes and facts with a JSON schema when the model has structured output and cites only ledger items', function () {
    $note = fallbackScene();
    $this->fakeModels()->replyWith(json_encode([
        'answer' => 'Both like Portishead.',
        'cited_node_ids' => ['a-ph', 'p-invented'],
        'cited_edge_ids' => ['edge-invented'],
        'cited_note_ids' => [$note->id, 'note-of-another-realm'],
    ]));

    $answer = fallbackAnswer('What do Bas and Eva like?');

    $request = $this->fakeModels()->chatRequests()[0];
    expect($request['format'])->toBeArray()
        ->and($request['format']['required'])->toContain('answer')
        ->and($request['messages'][0]['content'])->toContain($note->id)->toContain('Bas (p-bas) LIKES Portishead (a-ph)')->toContain('p-bas')
        ->and($request['messages'][1])->toBe(['role' => 'user', 'content' => 'What do Bas and Eva like?'])
        ->and(array_map(fn (Citation $citation): array => [$citation->kind, $citation->id], $answer->citations))
        ->toBe([['node', 'a-ph'], ['note', $note->id]]);
});

it('sends no format to a model without structured output and reads JSON inside text leniently', function () {
    fallbackScene();
    agentQueryModel($this->realm, 'local', ['tool_calling' => false, 'structured_output' => false]);
    $this->fakeModels()->replyWith('Sure! {"answer": "Portishead.", "cited_node_ids": ["a-ph"]} Hope that helps.');

    $answer = fallbackAnswer('What do Bas and Eva like?', FallbackReason::NoToolCalling);

    expect($this->fakeModels()->chatRequests()[0]['format'])->toBeNull()
        ->and($answer->text)->toBe('Portishead.')
        ->and($answer->citations[0]->id)->toBe('a-ph')
        ->and($answer->fallbackReason)->toBe(FallbackReason::NoToolCalling);
});

it('takes a plain text reply of a model without structured output as the answer without citations', function () {
    fallbackScene();
    agentQueryModel($this->realm, 'local', ['tool_calling' => false, 'structured_output' => false]);
    $this->fakeModels()->replyWith("  Bas and Eva both like Portishead.\n");

    $answer = fallbackAnswer('What do Bas and Eva like?', FallbackReason::NoToolCalling);

    expect($answer->text)->toBe('Bas and Eva both like Portishead.')
        ->and($answer->hasNoCitedSources())->toBeTrue();
});

it('fits the context into the budget of the model and never cites what did not fit', function () {
    $note = fallbackScene();
    agentQueryModel($this->realm, 'local', ['tool_calling' => true, 'structured_output' => true, 'context_size' => 1100]);
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Portishead.', 'cited_node_ids' => ['w-dummy'], 'cited_note_ids' => [$note->id]]));

    $answer = fallbackAnswer('What do Bas and Eva like?');

    $system = $this->fakeModels()->chatRequests()[0]['messages'][0]['content'];
    $context = mb_substr($system, mb_strpos($system, '[note '));
    $cited = array_map(fn (Citation $citation): string => $citation->id, $answer->citations);
    expect(mb_strlen($context))->toBeLessThanOrEqual((1100 - 1024) * 3 - mb_strlen('What do Bas and Eva like?'))
        ->and($context)->toContain($note->id)
        ->and(str_contains($context, 'p-eva') && str_contains($context, 'w-dummy'))->toBeFalse()
        ->and($cited)->toBe(str_contains($context, 'w-dummy') ? ['w-dummy', $note->id] : [$note->id]);
});

it('answers without a chat call when the tools find nothing', function () {
    $answer = fallbackAnswer('Who likes Portishead?');

    expect($this->fakeModels()->chatRequests())->toBe([])
        ->and($answer->text)->toBe(FallbackPipeline::NOTHING_FOUND)
        ->and($answer->hasNoCitedSources())->toBeTrue();
});

it('throws CouldNotAnswer when the chat call fails', function () {
    fallbackScene();
    $this->fakeModels()->replyWith(new ModelTimeout('slow'));

    fallbackAnswer('What do Bas and Eva like?');
})->throws(CouldNotAnswer::class);

it('throws CouldNotAnswer when the reply holds no answer', function () {
    fallbackScene();
    $this->fakeModels()->replyWith('{"cited_node_ids": []}');

    fallbackAnswer('What do Bas and Eva like?');
})->throws(CouldNotAnswer::class);
