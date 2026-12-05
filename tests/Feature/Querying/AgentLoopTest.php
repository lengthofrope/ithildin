<?php

use App\Graph\GraphSchema;
use App\ModelProviders\ChatMessage;
use App\ModelProviders\ToolDefinition;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Querying\AgentAnswerer;
use App\Querying\AgentTool;
use App\Querying\AgentTools;
use App\Querying\Citation;
use App\Querying\QueryAnswer;
use App\Querying\ToolContext;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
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
            ['name' => 'find_entity', 'arguments' => ['name' => 'Bas'], 'nodes' => 1, 'edges' => 0, 'notes' => 0, 'error' => null],
            ['name' => 'common_neighbors', 'arguments' => ['a' => 'p-bas', 'b' => 'p-eva'], 'nodes' => 3, 'edges' => 2, 'notes' => 0, 'error' => null],
        ])
        ->and($requests)->toHaveCount(3)
        ->and(array_map(fn (ChatMessage $message): string => $message->toolName, $toolResults))->toBe(['find_entity', 'common_neighbors'])
        ->and($toolResults[1]->content)->toContain('Portishead');
});
