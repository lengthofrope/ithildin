<?php

use App\Graph\GraphSchema;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\Exceptions\ModelAuthenticationFailed;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelResponseInvalid;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ToolCall;
use App\ModelProviders\ToolDefinition;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Querying\AgentAnswerer;
use App\Querying\AgentPrompt;
use App\Querying\AgentTool;
use App\Querying\AgentTools;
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
    $this->realm = Realm::factory()->create(['name' => 'Music']);
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    $this->admin = User::factory()->create(['is_global_admin' => true]);
});

/**
 * The names of the tools offered to the user in the test realm.
 *
 * @return list<string>
 */
function offeredToolNames(User $user, Realm $realm): array
{
    return array_map(fn (AgentTool $tool): string => $tool->name(), app(AgentTools::class)->for(new ToolContext($user, $realm)));
}

it('offers the five filtered tools to a member and adds run_cypher for a global admin', function () {
    $five = ['find_entity', 'get_neighbors', 'shortest_path', 'common_neighbors', 'search_notes'];

    expect(offeredToolNames($this->member, $this->realm))->toBe($five)
        ->and(offeredToolNames($this->admin, $this->realm))->toBe([...$five, 'run_cypher']);
});

it('leaves run_cypher out for a global admin when the realm query model is on an external provider', function (string $location) {
    agentQueryModel($this->realm, $location);

    expect(offeredToolNames($this->admin, $this->realm))->not->toContain('run_cypher');
})->with(['eu', 'us']);

it('offers run_cypher to a global admin when the realm query model is on a local provider', function () {
    agentQueryModel($this->realm, 'local');

    expect(offeredToolNames($this->admin, $this->realm))->toContain('run_cypher');
});

/**
 * Write the shared-taste scene into the test realm from a shared note of the member: Bas and Eva both like Portishead.
 */
function agentScene(): Note
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => 'Bas and Eva both like Portishead.']);
    queryingWrite($note, ['p-bas' => ['Person', 'Bas'], 'p-eva' => ['Person', 'Eva'], 'a-ph' => ['Artist', 'Portishead']], [['LIKES', 'p-bas', 'a-ph'], ['LIKES', 'p-eva', 'a-ph']]);

    return $note;
}

/**
 * Ask the member's question in the test realm.
 *
 * @param list<array{question: string, answer: string}> $history
 */
function agentAsk(string $question, array $history = [], ?User $user = null): QueryAnswer
{
    return app(AgentAnswerer::class)->ask($user ?? test()->member, test()->realm, $question, $history);
}

it('sends a system prompt with the realm, today and the ontology but no permission rules', function () {
    $this->travelTo(new DateTimeImmutable('2026-12-05 09:00:00'));
    $this->fakeModels()->replyWithToolCalls(agentCall('answer', ['answer' => 'Nothing yet.']));

    agentAsk('Who likes Portishead?');

    $system = $this->fakeModels()->toolChatRequests()[0]['messages'][0];
    expect($system->role)->toBe(ChatMessage::SYSTEM)
        ->and($system->content)->toContain('"Music"')
        ->toContain('2026-12-05')
        ->toContain('Person')
        ->toContain('Artist')
        ->toContain('LIKES')
        ->toContain('PARTNER_OF')
        ->not->toContain('MENTIONED_IN')
        ->not->toContain('SAME_AS')
        ->not->toContain('private')
        ->not->toContain('visib')
        ->not->toContain('permission')
        ->not->toContain('realm_id');
});

it('sends the last history turns as user and assistant messages before the question', function () {
    config()->set('ithildin.agent.history_turns', 2);
    $this->fakeModels()->replyWithToolCalls(agentCall('answer', ['answer' => 'Eva.']));
    $history = [
        ['question' => 'Q1', 'answer' => 'A1'],
        ['question' => 'Q2', 'answer' => 'A2'],
        ['question' => 'Q3', 'answer' => 'A3'],
    ];

    agentAsk('And who else?', $history);

    $messages = array_slice($this->fakeModels()->toolChatRequests()[0]['messages'], 1);
    expect(array_map(fn (ChatMessage $message): array => [$message->role, $message->content], $messages))->toBe([
        ['user', 'Q2'], ['assistant', 'A2'],
        ['user', 'Q3'], ['assistant', 'A3'],
        ['user', 'And who else?'],
    ]);
});

it('offers the tool definitions plus the terminal answer tool', function () {
    $this->fakeModels()->replyWithToolCalls(agentCall('answer', ['answer' => 'Nothing yet.']));

    agentAsk('Who likes Portishead?');

    expect(array_map(fn (ToolDefinition $tool): string => $tool->name, $this->fakeModels()->toolChatRequests()[0]['tools']))
        ->toBe(['find_entity', 'get_neighbors', 'shortest_path', 'common_neighbors', 'search_notes', 'answer']);
});

it('runs the tools the model calls with the caller context and answers with mode agent and a tool log', function () {
    $note = agentScene();
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Bas']))
        ->replyWithToolCalls(agentCall('common_neighbors', ['a' => 'p-bas', 'b' => 'p-eva']))
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'Both like Portishead.', 'cited_node_ids' => ['a-ph', 'p-unknown'], 'cited_note_ids' => [$note->id]]));

    $answer = agentAsk('What do Bas and Eva both like?');

    $requests = $this->fakeModels()->toolChatRequests();
    $toolResults = array_values(array_filter($requests[2]['messages'], fn (ChatMessage $message): bool => $message->role === ChatMessage::TOOL));
    expect($answer->text)->toBe('Both like Portishead.')
        ->and($answer->mode)->toBe(QueryAnswer::MODE_AGENT)
        ->and($answer->fallbackReason)->toBeNull()
        ->and(array_map(fn (Citation $citation): string => $citation->id, $answer->citations))->toBe(['a-ph'])
        ->and($answer->toolLog)->toBe([
            ['name' => 'find_entity', 'arguments' => ['name' => 'Bas'], 'nodes' => 1, 'edges' => 0, 'notes' => 0, 'note_ids' => [], 'error' => null],
            ['name' => 'common_neighbors', 'arguments' => ['a' => 'p-bas', 'b' => 'p-eva'], 'nodes' => 3, 'edges' => 2, 'notes' => 0, 'note_ids' => [], 'error' => null],
        ])
        ->and($requests)->toHaveCount(3)
        ->and(array_map(fn (ChatMessage $message): string => $message->toolName, $toolResults))->toBe(['find_entity', 'common_neighbors'])
        ->and($toolResults[1]->content)->toContain('Portishead');
});

/**
 * The tool results the model received in the given request, in order.
 *
 * @return list<ChatMessage>
 */
function agentToolResults(int $request): array
{
    return array_values(array_filter(
        test()->fakeModels()->toolChatRequests()[$request]['messages'],
        fn (ChatMessage $message): bool => $message->role === ChatMessage::TOOL,
    ));
}

it('answers an unknown tool with an error result the model can act on and goes on', function () {
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('delete_everything', ['all' => true]))
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'I cannot do that.']));

    $answer = agentAsk('Delete it all.');

    expect($answer->mode)->toBe(QueryAnswer::MODE_AGENT)
        ->and(agentToolResults(1)[0]->content)->toContain('There is no tool \"delete_everything\"')->toContain('find_entity')
        ->and($answer->toolLog[0]['name'])->toBe('delete_everything')
        ->and($answer->toolLog[0]['error'])->toContain('There is no tool');
});

it('answers run_cypher from a non-admin with an error result and runs no query', function () {
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('run_cypher', ['query' => 'MATCH (n) DETACH DELETE n']))
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'No.']));
    $this->graph()->run("CREATE (:Probe {id: 'still-here'})");

    $answer = agentAsk('Run this.');

    expect($answer->toolLog[0]['error'])->toContain('There is no tool "run_cypher"')
        ->and($this->graph()->run('MATCH (p:Probe) RETURN count(p) AS c')->first()->get('c'))->toBe(1);
});

it('counts an unknown tool call as a step', function () {
    config()->set('ithildin.agent.max_steps', 2);
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('no_such_tool'))
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Bas']));

    $answer = agentAsk('Who is Bas?');

    expect($answer->fallbackReason)->toBe(FallbackReason::StepLimit)
        ->and($this->fakeModels()->toolChatRequests())->toHaveCount(2);
});

it('sends one corrective message after a reply without tool calls', function () {
    $this->fakeModels()
        ->replyWith('Bas likes Portishead, I think.')
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'Bas likes Portishead.']));

    $answer = agentAsk('What does Bas like?');

    $last = array_slice($this->fakeModels()->toolChatRequests()[1]['messages'], -2);
    expect($answer->mode)->toBe(QueryAnswer::MODE_AGENT)
        ->and([$last[0]->role, $last[0]->content])->toBe([ChatMessage::ASSISTANT, 'Bas likes Portishead, I think.'])
        ->and([$last[1]->role, $last[1]->content])->toBe([ChatMessage::USER, AgentPrompt::CORRECTION]);
});

it('sends no empty assistant message after an empty reply without tool calls', function () {
    $this->fakeModels()
        ->replyWith('')
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'Bas likes Portishead.']));

    $answer = agentAsk('What does Bas like?');

    $last = array_slice($this->fakeModels()->toolChatRequests()[1]['messages'], -2);
    expect($answer->mode)->toBe(QueryAnswer::MODE_AGENT)
        ->and([$last[0]->role, $last[0]->content])->toBe([ChatMessage::USER, 'What does Bas like?'])
        ->and([$last[1]->role, $last[1]->content])->toBe([ChatMessage::USER, AgentPrompt::CORRECTION]);
});

it('runs the data tools of a reply before its answer call so their items can be cited', function () {
    agentScene();
    $this->fakeModels()->replyWithToolCalls(
        agentCall('answer', ['answer' => 'Portishead.', 'cited_node_ids' => ['a-ph']]),
        agentCall('find_entity', ['name' => 'Portishead']),
    );

    $answer = agentAsk('Who is Portishead?');

    expect($answer->mode)->toBe(QueryAnswer::MODE_AGENT)
        ->and(array_map(fn (Citation $citation): string => $citation->id, $answer->citations))->toBe(['a-ph'])
        ->and(array_column($answer->toolLog, 'name'))->toBe(['find_entity']);
});

it('ends in the fallback with reason malformed after two malformed steps in a row', function (array $replies) {
    foreach ($replies as $reply) {
        $reply instanceof ToolCall ? $this->fakeModels()->replyWithToolCalls($reply) : $this->fakeModels()->replyWith($reply);
    }

    $answer = agentAsk('What does Bas like?');

    expect($answer->mode)->toBe(QueryAnswer::MODE_FALLBACK)
        ->and($answer->fallbackReason)->toBe(FallbackReason::Malformed)
        ->and($answer->text)->toBe(FallbackPipeline::NOTHING_FOUND)
        ->and($this->fakeModels()->toolChatRequests())->toHaveCount(2);
})->with([
    'two replies without tool calls' => [['Hmm.', 'Still thinking.']],
    'two unknown tools' => fn () => [agentCall('nope'), agentCall('nope_again')],
    'invalid arguments twice' => fn () => [agentCall('get_neighbors', ['id' => 'p-bas', 'depth' => 3]), agentCall('find_entity', [])],
    'an answer without text, then unreadable tool calls' => fn () => [agentCall('answer', ['answer' => '  ']), new ModelResponseInvalid('arguments are not an object')],
]);

it('resets the malformed count after a well formed step', function () {
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('nope'))
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Bas']))
        ->replyWithToolCalls(agentCall('nope'))
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'Done.']));

    expect(agentAsk('Who is Bas?')->mode)->toBe(QueryAnswer::MODE_AGENT);
});

it('lets the fallback answer with reason step_limit after max_steps tool steps without an answer', function () {
    config()->set('ithildin.agent.max_steps', 3);
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Bas']))
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Eva']))
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Portishead']))
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'Too late.']));

    $answer = agentAsk('Who is Bas?');

    expect($answer->mode)->toBe(QueryAnswer::MODE_FALLBACK)
        ->and($answer->fallbackReason)->toBe(FallbackReason::StepLimit)
        ->and($this->fakeModels()->toolChatRequests())->toHaveCount(3)
        ->and(array_column(array_slice($answer->toolLog, 0, 3), 'name'))->toBe(['find_entity', 'find_entity', 'find_entity'])
        ->and($answer->toolLog[3]['name'])->toBe('search_notes');
});

it('never sends a tool request to a query model without tool calling and lets the fallback answer', function () {
    agentQueryModel($this->realm, 'local', ['tool_calling' => false, 'structured_output' => true]);
    $note = agentScene();
    app(NoteEmbedder::class)->embed($note);
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Portishead.', 'cited_node_ids' => ['a-ph'], 'cited_edge_ids' => [], 'cited_note_ids' => [$note->id]]));

    $answer = agentAsk('What do Bas and Eva like?');

    expect($this->fakeModels()->toolChatRequests())->toBe([])
        ->and($answer->mode)->toBe(QueryAnswer::MODE_FALLBACK)
        ->and($answer->fallbackReason)->toBe(FallbackReason::NoToolCalling)
        ->and($answer->text)->toBe('Portishead.')
        ->and(array_map(fn (Citation $citation): string => $citation->id, $answer->citations))->toBe(['a-ph', $note->id]);
});

it('switches to the fallback with reason model_failed when a model call fails in the loop', function (Throwable $failure) {
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Bas']))
        ->replyWith($failure);

    $answer = agentAsk('Who is Bas?');

    expect($answer->mode)->toBe(QueryAnswer::MODE_FALLBACK)
        ->and($answer->fallbackReason)->toBe(FallbackReason::ModelFailed)
        ->and($answer->toolLog[0]['name'])->toBe('find_entity');
})->with([
    'timeout' => fn () => new ModelTimeout('slow'),
    'HTTP error' => fn () => new ModelHttpError(500, 'server error'),
    'wrong key' => fn () => new ModelAuthenticationFailed(401, 'refused'),
]);

it('throws CouldNotAnswer when the fallback chat fails too', function () {
    agentScene();
    $this->fakeModels()->failWith(new ModelTimeout('slow'));

    agentAsk('What do Bas and Eva like?');
})->throws(CouldNotAnswer::class);
