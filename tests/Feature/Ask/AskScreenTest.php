<?php

use App\Graph\GraphSchema;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

require_once __DIR__.'/../../Fixtures/querying/graph.php';
require_once __DIR__.'/../../Fixtures/querying/agent.php';

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    config()->set('ithildin.retrieval', ['top_k' => 5, 'min_similarity' => 0.2, 'fallback_context_size' => 8192]);
    $this->realm = Realm::factory()->create(['name' => 'Family']);
    $this->member = User::factory()->create();
    app(MembershipManager::class)->add($this->member, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    $this->member->refresh();
});

/**
 * Capture and embed a shared note in the test realm and write the given nodes from it.
 *
 * @param array<string, array{0: string, 1: string}> $nodes
 */
function askScreenNote(string $text, array $nodes = [], string $createdAt = '2026-03-12 10:00:00'): Note
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => $text, 'created_at' => $createdAt]);
    app(NoteEmbedder::class)->embed($note);
    if ($nodes !== []) {
        queryingWrite($note, $nodes, []);
    }

    return $note;
}

it('shows the question field for the active realm and the realm with the model location in the header', function () {
    $this->actingAs($this->member)->get('/ask')
        ->assertOk()
        ->assertSee('name="question"', false)
        ->assertSeeText('Ask the Family realm')
        ->assertSeeText('Family · local');
});

it('makes the Ask navigation item a live link', function () {
    $this->actingAs($this->member)->get('/ask')
        ->assertSee('href="'.route('ask.show').'"', false);
});

it('answers through the agent with cited notes and people as links and the tools used', function () {
    $anna = askScreenNote('Anna lives in Utrecht', ['p-anna' => ['Person', 'Anna']]);
    askScreenNote('The garden needs water');
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('find_entity', ['name' => 'Anna']))
        ->replyWithToolCalls(agentCall('search_notes', ['query' => 'Anna Utrecht']))
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'Anna lives in Utrecht.', 'cited_node_ids' => ['p-anna'], 'cited_note_ids' => [$anna->id]]));

    $this->actingAs($this->member)->post('/ask', ['question' => 'Where does Anna live in Utrecht'])
        ->assertOk()
        ->assertSeeText('Anna lives in Utrecht.')
        ->assertSeeText('How Ithildin knows')
        ->assertSeeText('find_entity')
        ->assertSeeText('search_notes')
        ->assertSee('href="'.url('/notes/'.$anna->id).'"', false)
        ->assertSee('href="'.route('graph.people.show', 'p-anna').'"', false)
        ->assertDontSeeText('The garden needs water')
        ->assertDontSeeText('Answered by the fixed search pipeline');
});

it('shows the newest turn first and sends the earlier turns to the agent', function () {
    $this->fakeModels()
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'First answer.']))
        ->replyWithToolCalls(agentCall('answer', ['answer' => 'Second answer.']));

    $this->actingAs($this->member)->post('/ask', ['question' => 'First question']);
    $response = $this->actingAs($this->member)->post('/ask', ['question' => 'Second question']);

    $response->assertSeeTextInOrder(['Second question', 'Second answer.', 'First question', 'First answer.']);
    $messages = array_map(fn ($m) => $m->content, $this->fakeModels()->toolChatRequests()[1]['messages']);
    expect($messages)->toContain('First question')->toContain('First answer.');
});

it('shows another realm no history and clears the history on request', function () {
    $this->fakeModels()->replyWithToolCalls(agentCall('answer', ['answer' => 'First answer.']));
    $this->actingAs($this->member)->post('/ask', ['question' => 'First question']);

    $other = Realm::factory()->create(['name' => 'Work']);
    app(MembershipManager::class)->add($this->member, $other, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($this->member, $other);
    $this->actingAs($this->member->refresh())->get('/ask')->assertDontSeeText('First question');

    app(ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    $this->actingAs($this->member->refresh())->get('/ask')->assertSeeText('First question');
    $this->actingAs($this->member)->delete('/ask')->assertRedirect(route('ask.show'));
    $this->actingAs($this->member)->get('/ask')->assertDontSeeText('First question');
});

it('expands only the newest turn and collapses the sources of every turn', function () {
    $turn = fn (string $question, string $answer) => [
        'question' => $question, 'answer' => $answer,
        'citations' => [['kind' => 'node', 'id' => 'w1', 'label' => 'Dummy', 'origin' => 'user', 'type' => 'Work']],
        'mode' => 'agent', 'fallback_reason' => null, 'tool_log' => [],
    ];

    $html = $this->actingAs($this->member)
        ->withSession(['ask.history.'.$this->realm->id => [$turn('Older question', 'Older answer.'), $turn('Newest question', 'Newest answer.')]])
        ->get('/ask')->assertOk()->getContent();

    preg_match_all('/<details class="ask__turn"([^>]*)>\s*<summary class="ask__question">([^<]*)<\/summary>/', $html, $turns);
    preg_match_all('/<details class="ask__sources"([^>]*)>/', $html, $sources);

    expect(array_map('trim', $turns[2]))->toBe(['Newest question', 'Older question'])
        ->and(array_map(fn ($attributes) => str_contains($attributes, ' open'), $turns[1]))->toBe([true, false])
        ->and($sources[1])->toHaveCount(2)
        ->and(array_filter($sources[1], fn ($attributes) => str_contains($attributes, ' open')))->toBe([]);
});

it('marks enrichment facts', function () {
    $turn = [
        'question' => 'What is Dummy', 'answer' => 'It is an album.',
        'citations' => [['kind' => 'edge', 'id' => 'e1', 'label' => 'Portishead MADE Dummy', 'origin' => 'enrichment', 'type' => null]],
        'mode' => 'agent', 'fallback_reason' => null, 'tool_log' => [],
    ];

    $this->actingAs($this->member)->withSession(['ask.history.'.$this->realm->id => [$turn]])->get('/ask')
        ->assertSeeText('Portishead MADE Dummy')
        ->assertSeeText('Added by enrichment');
});

it('says the fixed search pipeline answered, with the reason', function () {
    agentQueryModel($this->realm, 'local', ['tool_calling' => false, 'structured_output' => true]);
    $note = askScreenNote('Anna lives in Utrecht');
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Anna lives in Utrecht.', 'cited_node_ids' => [], 'cited_edge_ids' => [], 'cited_note_ids' => [$note->id]]));

    $this->actingAs($this->member)->post('/ask', ['question' => 'Where does Anna live in Utrecht'])
        ->assertOk()
        ->assertSeeText('Answered by the fixed search pipeline')
        ->assertSeeText('The query model cannot call tools.')
        ->assertSeeText('Anna lives in Utrecht.');
});

it('says the question could not be answered and stores no turn when the query model fails', function () {
    agentQueryModel($this->realm, 'local', ['tool_calling' => false, 'structured_output' => true]);
    askScreenNote('Anna lives in Utrecht');
    $this->fakeModels()->failWith(new ModelTimeout('slow'));

    $this->actingAs($this->member)->post('/ask', ['question' => 'Where does Anna live in Utrecht'])
        ->assertOk()
        ->assertSeeText('Could not answer');

    $this->actingAs($this->member)->get('/ask')->assertDontSeeText('Where does Anna live in Utrecht');
});

it('rejects a missing, non-string or over-long question with a field error', function (mixed $question) {
    $this->actingAs($this->member)->postJson('/ask', ['question' => $question])
        ->assertStatus(422)
        ->assertJsonValidationErrors('question');

    expect($this->fakeModels()->toolChatRequests())->toBe([]);
})->with([
    'missing' => [null],
    'array' => [['a']],
    'too long' => [str_repeat('a', 2001)],
]);

it('accepts a question of exactly 2000 characters', function () {
    $this->fakeModels()->replyWithToolCalls(agentCall('answer', ['answer' => 'Fine.']));

    $this->actingAs($this->member)->postJson('/ask', ['question' => str_repeat('a', 2000)])
        ->assertOk();
});

it('redirects guests to sign in', function () {
    $this->get('/ask')->assertRedirect('/login');
    $this->post('/ask', ['question' => 'x'])->assertRedirect('/login');
    $this->delete('/ask')->assertRedirect('/login');
});

it('shows an Ask card on Home that posts the question to the Ask screen', function () {
    $this->actingAs($this->member)->get('/')
        ->assertOk()
        ->assertSee('action="'.route('ask.store').'"', false)
        ->assertSee('name="question"', false)
        ->assertSee('maxlength="2000"', false)
        ->assertSee('Ask the Family realm');
});

it('shows the field error on Home when a question posted from Home is rejected', function () {
    $this->actingAs($this->member)->from('/')->followingRedirects()->post('/ask', ['question' => '   '])
        ->assertOk()
        ->assertSee('id="home-ask-error"', false);
});

it('shows no Ask card on Home to a user without a realm', function () {
    $this->actingAs(User::factory()->create())->get('/')
        ->assertOk()
        ->assertDontSee('name="question"', false);
});
