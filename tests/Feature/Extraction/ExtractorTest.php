<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Extraction\Extractor;
use App\Extraction\OntologyTypeProposalStatus;
use App\Graph\EdgeWrite;
use App\Graph\GraphSchema;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\ModelProviders\ModelRole;
use App\Models\Extraction;
use App\Models\ModelRoleDefault;
use App\Models\Note;
use App\Models\OntologyTypeProposal;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create(['name' => 'Bas']);
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    $earlier = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $this->author->id, visibility: NoteVisibility::Shared, sourceNoteId: $earlier->id),
        nodes: [new NodeWrite('Person', 'person-cas', ['name' => 'Cas']), new NodeWrite('Artist', 'artist-bjork', ['name' => 'Björk'])],
        edges: [new EdgeWrite('LIKES', 'person-cas', 'artist-bjork')],
    ));
    $this->note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id, 'text' => 'I am a big fan of Björk']);
});

/**
 * A schema-valid reply: Bas is a fan of the candidate Björk, plus an edge with an unknown type.
 */
function validExtractionReply(): string
{
    return json_encode([
        'nodes' => [
            ['key' => 'me', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'bjork', 'id' => 'artist-bjork', 'label' => 'Artist', 'properties' => ['name' => 'Björk']],
        ],
        'edges' => [
            ['from' => 'me', 'type' => 'IS_FAN_OF', 'to' => 'bjork', 'valid_from' => null, 'confidence' => 0.9],
            ['from' => 'me', 'type' => 'WORSHIPS', 'to' => 'bjork', 'valid_from' => null, 'confidence' => 0.4],
        ],
        'new_types' => [],
    ]);
}

/**
 * The number of nodes and relationships in the test graph.
 */
function graphSize(): array
{
    $row = test()->graph()->run('MATCH (n) OPTIONAL MATCH (n)-[r]->() RETURN count(DISTINCT n) AS nodes, count(r) AS edges')->first();

    return [$row->get('nodes'), $row->get('edges')];
}

it('stores the parsed items with the report, the model and a proposed status', function () {
    $this->fakeModels()->replyWith(validExtractionReply());

    $extraction = app(Extractor::class)->extract($this->note);

    expect($extraction->status)->toBe(ExtractionStatus::Proposed)
        ->and($extraction->note_id)->toBe($this->note->id)
        ->and($extraction->realm_id)->toBe($this->realm->id)
        ->and($extraction->attempts)->toBe(1)
        ->and($extraction->error)->toBeNull()
        ->and($extraction->model)->not->toBeNull()
        ->and($extraction->output_hash)->toHaveLength(64)
        ->and($extraction->report['dropped'])->toHaveCount(1)
        ->and($extraction->report['dropped'][0]['reason'])->toBe('Unknown relationship type "WORSHIPS".');

    $items = $extraction->items()->orderBy('id')->get();
    expect($items->pluck('key')->all())->toBe(['me', 'bjork', 'me-LIKES->bjork'])
        ->and($items->pluck('realm_id')->unique()->all())->toBe([$this->realm->id])
        ->and($items[1]->suggested_match)->toBe(['id' => 'artist-bjork', 'label' => 'Artist', 'name' => 'Björk'])
        ->and($items[2]->proposal['type'])->toBe('LIKES')
        ->and($items[2]->confidence)->toBe(0.9)
        ->and($items->pluck('status')->unique()->all())->toBe([ExtractionItemStatus::Proposed]);
});

it('sends the ontology, the candidate ids and the schema as format to the realm\'s extraction model', function () {
    $this->fakeModels()->replyWith(validExtractionReply());

    app(Extractor::class)->extract($this->note);

    $request = $this->fakeModels()->chatRequests()[0];
    $text = implode("\n", array_column($request['messages'], 'content'));
    expect($request['format'])->toBe(app(App\Extraction\ExtractionSchema::class)->schema())
        ->and($text)->toContain('LIKES: Person ->')->toContain('Artist (named by name')
        ->and($text)->toContain('[artist-bjork] Artist: Björk')
        ->and($text)->toContain('I am a big fan of Björk');
});

it('leaves the graph unchanged', function () {
    $before = graphSize();
    $this->fakeModels()->replyWith(validExtractionReply());

    app(Extractor::class)->extract($this->note);

    expect(graphSize())->toBe($before);
});

it('retries once with the validation errors and stores the second, valid reply', function (string $invalid, string $error) {
    $this->fakeModels()->replyWith($invalid, validExtractionReply());

    $extraction = app(Extractor::class)->extract($this->note);

    $retry = $this->fakeModels()->chatRequests()[1]['messages'];
    expect($this->fakeModels()->chatRequests())->toHaveCount(2)
        ->and($retry[2])->toBe(['role' => 'assistant', 'content' => $invalid])
        ->and($retry[3]['role'])->toBe('user')
        ->and($retry[3]['content'])->toContain($error)
        ->and($extraction->status)->toBe(ExtractionStatus::Proposed)
        ->and($extraction->items()->count())->toBe(3);
})->with([
    'schema violation' => ['{"nodes": [], "edges": []}', '$: missing required property "new_types"'],
    'truncated JSON' => ['{"nodes": [{"key": "me", "id": null, "label": "Pers', '$: not valid JSON'],
    'not JSON at all' => ['Sure! Here are the facts:', '$: not valid JSON'],
]);

it('marks the extraction failed with the reason and stores no items after a second invalid reply', function (string $invalid, string $reason) {
    $this->fakeModels()->replyWith($invalid, $invalid);

    $extraction = app(Extractor::class)->extract($this->note);

    expect($extraction->status)->toBe(ExtractionStatus::Failed)
        ->and($extraction->error)->toContain('invalid response twice')->toContain($reason)
        ->and($extraction->items()->count())->toBe(0)
        ->and(OntologyTypeProposal::count())->toBe(0)
        ->and($this->fakeModels()->chatRequests())->toHaveCount(2);
})->with([
    'schema violation' => ['{"nodes": "Björk", "edges": [], "new_types": []}', '$.nodes: must be of type array'],
    'truncated JSON' => ['{"nodes": [], "edges": [', '$: not valid JSON'],
]);

it('marks an empty proposal reviewed at once', function () {
    $this->fakeModels()->replyWith('{"nodes": [], "edges": [], "new_types": []}');

    $extraction = app(Extractor::class)->extract($this->note);

    expect($extraction->status)->toBe(ExtractionStatus::Reviewed)->and($extraction->items()->count())->toBe(0);
});

it('stores items that use a proposed new type as waiting, with a proposed type row', function () {
    $this->fakeModels()->replyWith(json_encode([
        'nodes' => [
            ['key' => 'me', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'stamps', 'id' => null, 'label' => 'Collection', 'properties' => ['name' => 'Stamps']],
        ],
        'edges' => [['from' => 'me', 'type' => 'COLLECTS', 'to' => 'stamps', 'valid_from' => '2020', 'confidence' => 0.7]],
        'new_types' => [['kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects things']],
    ]));

    $extraction = app(Extractor::class)->extract($this->note);

    $proposal = OntologyTypeProposal::sole();
    expect($proposal->only(['kind', 'name', 'description', 'realm_id', 'extraction_id']))->toBe([
        'kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects things', 'realm_id' => $this->realm->id, 'extraction_id' => $extraction->id,
    ])->and($proposal->status)->toBe(OntologyTypeProposalStatus::Proposed)
        ->and($extraction->items()->where('key', 'me-COLLECTS->stamps')->sole()->status)->toBe(ExtractionItemStatus::WaitingType)
        ->and($extraction->status)->toBe(ExtractionStatus::Proposed);
});

it('marks the extraction failed with the reason when the realm has no extraction model', function () {
    ModelRoleDefault::query()->where('role', ModelRole::Extraction)->delete();

    $extraction = app(Extractor::class)->extract($this->note);

    expect($extraction->status)->toBe(ExtractionStatus::Failed)
        ->and($extraction->error)->toBe('No enabled model is configured for the extraction role.')
        ->and($this->fakeModels()->chatRequests())->toBe([]);
});

it('lets a timeout through for the queue to retry and keeps the extraction without items', function () {
    $this->fakeModels()->failWith(new ModelTimeout('slow'));
    $extraction = Extraction::create(['note_id' => $this->note->id, 'realm_id' => $this->realm->id, 'status' => ExtractionStatus::Queued]);

    expect(fn () => app(Extractor::class)->extract($this->note, $extraction))->toThrow(ModelTimeout::class);
    expect($extraction->fresh()->status)->toBe(ExtractionStatus::Running)
        ->and($extraction->fresh()->attempts)->toBe(1)
        ->and($extraction->items()->count())->toBe(0);
});

it('runs a queued extraction and counts its attempts', function () {
    $extraction = Extraction::create(['note_id' => $this->note->id, 'realm_id' => $this->realm->id, 'status' => ExtractionStatus::Queued, 'attempts' => 1]);
    $this->fakeModels()->replyWith(validExtractionReply());

    $result = app(Extractor::class)->extract($this->note, $extraction);

    expect($result->id)->toBe($extraction->id)->and($result->attempts)->toBe(2)->and(Extraction::count())->toBe(1);
});

it('supersedes the extraction of a withdrawn note without calling the model', function () {
    Note::query()->whereKey($this->note->id)->update(['withdrawn_at' => now()]);

    $extraction = app(Extractor::class)->extract($this->note->fresh());

    expect($extraction->status)->toBe(ExtractionStatus::Superseded)->and($this->fakeModels()->chatRequests())->toBe([]);
});
