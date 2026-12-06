<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphSchema;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\ModelProviders\ChatClient;
use App\ModelProviders\ModelClientFactory;
use App\ModelProviders\ModelRole;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteEmbedder;
use App\Notes\NoteVisibility;
use App\Querying\AgentAnswerer;
use App\Querying\AgentPrompt;
use App\Querying\Citation;
use App\Querying\CitationLedger;
use App\Querying\FallbackPipeline;
use App\Querying\FallbackReason;
use App\Querying\QueryAnswer;
use App\Querying\ToolResult;
use App\Querying\Tools\GetNeighbors;
use App\Querying\ToolContext;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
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
    $this->context = new ToolContext($this->member, $this->realm);
});

/**
 * Write Bas who owns Dummy from a shared note, then a Discogs enrichment edge label Go Beat (Organization) RELEASED Dummy.
 */
function enrichedScene(): void
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->member->id, 'text' => 'Bas owns Dummy.']);
    app(NoteEmbedder::class)->embed($note);
    queryingWrite($note, ['p-bas' => ['Person', 'Bas'], 'w-dummy' => ['Work', 'Dummy']], [['OWNS', 'p-bas', 'w-dummy']]);

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: test()->realm->id,
        provenance: new Provenance(
            authorId: test()->member->id,
            visibility: NoteVisibility::Shared,
            origin: 'enrichment',
            validFrom: CarbonImmutable::parse('2026-12-02T00:00:00Z'),
            enrichmentId: 21,
            enrichmentSource: 'discogs',
            externalId: '249504',
            enrichedNodeId: 'w-dummy',
        ),
        nodes: [new NodeWrite('Organization', 'l-go', ['name' => 'Go Beat'], createOnly: true)],
        edges: [new EdgeWrite('RELEASED', 'l-go', 'w-dummy')],
    ));
}

it('returns enrichment_source and external_id on the edges of get_neighbors', function () {
    enrichedScene();

    $result = app(GetNeighbors::class)->run($this->context, ['id' => 'w-dummy']);
    $edges = collect(json_decode($result->payload, true)['edges'])->keyBy('type');

    expect($edges['RELEASED'])->toMatchArray(['origin' => 'enrichment', 'enrichment_source' => 'discogs', 'external_id' => '249504'])
        ->and($edges['OWNS']['enrichment_source'])->toBeNull()
        ->and($edges['OWNS']['external_id'])->toBeNull();
});

it('names the external database on a citation of an enrichment edge and nothing on a user edge', function (?string $stored, ?string $name) {
    $ledger = new CitationLedger();
    $ledger->record(ToolResult::data([], edges: [['id' => 'e-1', 'type' => 'RELEASED', 'from' => null, 'to' => null, 'origin' => $stored === null ? 'user' : 'enrichment', 'source_note_id' => null, 'valid_from' => null, 'valid_to' => null, 'enrichment_source' => $stored, 'external_id' => $stored === null ? null : '1']]));

    [$edge] = $ledger->cite([], ['e-1'], []);

    expect($edge->source)->toBe($name);
})->with([
    'discogs' => ['discogs', 'Discogs'],
    'tmdb' => ['tmdb', 'TMDB'],
    'musicbrainz' => ['musicbrainz', 'MusicBrainz'],
    'user edge' => [null, null],
    'unknown source' => ['bogus', null],
]);

it('tells the model that enrichment edges come from an external database and must be named', function () {
    $prompt = app(AgentPrompt::class)->system($this->context);

    expect($prompt)->toContain('origin enrichment come from an external database')
        ->toContain('name that database as its source')
        ->not->toContain('permission')
        ->not->toContain('visibility');
});

it('cites an enrichment edge with origin enrichment and source Discogs from a scripted agent answer', function () {
    enrichedScene();
    $edgeId = EdgeWrite::idOf($this->realm->id, 'enrichment', '21', 'RELEASED', 'l-go', 'w-dummy');
    $this->fakeModels()->replyWithToolCalls(
        agentCall('get_neighbors', ['id' => 'w-dummy']),
    )->replyWithToolCalls(
        agentCall('answer', ['answer' => 'Dummy was released by Go Beat, according to Discogs.', 'cited_edge_ids' => [$edgeId]]),
    );

    $answer = app(AgentAnswerer::class)->ask($this->member, $this->realm, 'Who released Dummy?', []);

    expect($answer->mode)->toBe(QueryAnswer::MODE_AGENT)
        ->and($answer->citations)->toHaveCount(1)
        ->and([$answer->citations[0]->origin, $answer->citations[0]->source])->toBe(['enrichment', 'Discogs']);
});

it('keeps the same citation fields in the fallback pipeline', function () {
    enrichedScene();
    $edgeId = EdgeWrite::idOf($this->realm->id, 'enrichment', '21', 'RELEASED', 'l-go', 'w-dummy');
    $this->fakeModels()->replyWith(json_encode(['answer' => 'Go Beat.', 'cited_node_ids' => [], 'cited_edge_ids' => [$edgeId], 'cited_note_ids' => []]));
    $client = app(ModelClientFactory::class)->chat(ModelRole::Query, $this->realm);

    $answer = app(FallbackPipeline::class)->answer($this->context, $client, 'Who released Dummy?', FallbackReason::StepLimit);

    expect($answer->citations)->toHaveCount(1)
        ->and([$answer->citations[0]->origin, $answer->citations[0]->source])->toBe(['enrichment', 'Discogs']);
});
