<?php

use App\Enrichment\Enricher;
use App\Enrichment\EnrichmentRemoval;
use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use App\Graph\EdgeWrite;
use App\Graph\EntitiesWritten;
use App\Graph\GraphAmendments;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Imports\ImportBatches;
use App\Imports\ImportReview;
use App\Imports\ImportUndo;
use App\Imports\ProposeImportBatch;
use App\Models\Enrichment;
use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\NoteFact;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    Event::fake([EntitiesWritten::class]);
    Http::preventStrayRequests();
    Http::fake(['api.discogs.com/releases/1234' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/enrichment/discogs/release-mezzanine.json')), true))]);
    $this->travelTo(CarbonImmutable::parse('2026-11-01T10:00:00Z'));

    $this->admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->admin);
    $settings->setKey($this->admin, EnrichmentSource::Discogs, 'discogs-secret-3333');
    $settings->enableSource($this->admin, EnrichmentSource::Discogs);

    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * Upload, propose and approve "Massive Attack MADE Mezzanine" with Discogs release 1234 into the realm, and return the batch with the id of the work.
 *
 * @return array{batch: ImportBatch, work: string}
 */
function enrichmentRebuildImport(Realm $realm, User $admin): array
{
    $path = tempnam(sys_get_temp_dir(), 'enrichment-rebuild');
    file_put_contents($path, "Artist,Title,release_id\nMassive Attack,Mezzanine,1234\n");
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);

    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);
    app(ImportReview::class)->approve($admin, $batch->fresh());

    $work = test()->graph()->run('MATCH (w:Work {realm_id: $r, title: "Mezzanine"}) RETURN w.id AS id', ['r' => $realm->id])->first()->get('id');

    return ['batch' => $batch->fresh(), 'work' => $work];
}

/**
 * Store a note fact of the author and write it the way the rebuild replays it: its nodes and edges at the note's time with confidence 1.0.
 *
 * @param  list<array{label: string, id: string, properties: array<string, mixed>}>  $nodes
 * @param  list<array{type: string, from: string, to: string}>  $edges
 */
function enrichmentRebuildNoteFact(Realm $realm, User $author, array $nodes, array $edges): Note
{
    $note = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $author->id]);
    NoteFact::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'payload' => ['nodes' => $nodes, 'edges' => $edges]]);

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realm->id,
        provenance: new Provenance(authorId: $author->id, visibility: $note->visibility, sourceNoteId: $note->id, confidence: 1.0, validFrom: $note->created_at),
        nodes: array_map(fn (array $node) => new NodeWrite($node['label'], $node['id'], $node['properties']), $nodes),
        edges: array_map(fn (array $edge) => new EdgeWrite($edge['type'], $edge['from'], $edge['to']), $edges),
    ));

    return $note;
}

/**
 * Enrich the work from Discogs release 1234 and return the done row.
 */
function enrichmentRebuildEnrich(Realm $realm, string $workId): Enrichment
{
    $enrichment = Enrichment::create(['realm_id' => $realm->id, 'node_id' => $workId, 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234']);
    app(Enricher::class)->enrich($enrichment);

    return $enrichment->fresh();
}

/**
 * Every node (id, labels, properties) and edge (type, endpoints, every property) of the realm, sorted.
 *
 * @return array{nodes: list<string>, edges: list<string>}
 */
function enrichmentRebuildSnapshot(int $realmId): array
{
    $nodes = [];
    $edges = [];

    foreach (test()->graph()->run('MATCH (n {realm_id: $r}) WHERE NOT n:Note RETURN n.id AS id, labels(n) AS labels, properties(n) AS props', ['r' => $realmId]) as $row) {
        $props = $row->get('props')->toArray();
        ksort($props);
        $nodes[] = $row->get('id').'|'.implode(',', $row->get('labels')->toArray()).'|'.json_encode($props);
    }

    foreach (test()->graph()->run('MATCH (a)-[r {realm_id: $r}]->(b) WHERE NOT a:Note AND NOT b:Note RETURN type(r) AS type, a.id AS a, b.id AS b, properties(r) AS props', ['r' => $realmId]) as $row) {
        $props = array_map(fn (mixed $value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d\TH:i:s.uP') : $value, $row->get('props')->toArray());
        ksort($props);
        $edges[] = $row->get('type').'|'.$row->get('a').'|'.$row->get('b').'|'.json_encode($props);
    }

    sort($nodes);
    sort($edges);

    return ['nodes' => $nodes, 'edges' => $edges];
}

/**
 * The ids of the enrichment edges of the realm, sorted.
 *
 * @return list<string>
 */
function enrichmentRebuildEdgeIds(int $realmId): array
{
    return test()->graph()->run('MATCH ()-[r {realm_id: $r, origin: "enrichment"}]->() RETURN r.id AS id ORDER BY id', ['r' => $realmId])->map(fn ($row) => $row->get('id'))->toArray();
}

it('rebuilds the same enrichment nodes, edges, ids and properties without a request or an announcement', function () {
    $work = enrichmentRebuildImport($this->realm, $this->admin)['work'];
    enrichmentRebuildNoteFact($this->realm, $this->admin, [
        ['label' => 'Person', 'id' => 'rb-anna', 'properties' => ['name' => 'Anna']],
        ['label' => 'Genre', 'id' => 'rb-trip-hop', 'properties' => ['name' => 'Trip-Hop']],
    ], [['type' => 'LISTENS_TO', 'from' => 'rb-anna', 'to' => 'rb-trip-hop']]);
    $enrichment = enrichmentRebuildEnrich($this->realm, $work);
    $before = enrichmentRebuildSnapshot($this->realm->id);
    $edgeIds = enrichmentRebuildEdgeIds($this->realm->id);
    Event::fake([EntitiesWritten::class]);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect($enrichment->status)->toBe(EnrichmentStatus::Done)
        ->and($edgeIds)->toHaveCount(4)
        ->and(enrichmentRebuildSnapshot($this->realm->id))->toBe($before)
        ->and(enrichmentRebuildEdgeIds($this->realm->id))->toBe($edgeIds)
        ->and($counts['enrichments'])->toBe(1);

    Http::assertSentCount(1);
    Event::assertNotDispatched(EntitiesWritten::class);
});

it('replays an enrichment after the rows of its second and before an amendment that closed one of its edges', function () {
    $this->freezeTime();
    $work = enrichmentRebuildImport($this->realm, $this->admin)['work'];
    enrichmentRebuildEnrich($this->realm, $work);
    $label = test()->graph()->run('MATCH (:Organization)-[r:RELEASED]->() RETURN r.id AS id')->first()->get('id');
    $amendment = app(GraphAmendments::class)->close($this->admin, $this->realm, $label, CarbonImmutable::now()->addDay());
    $before = enrichmentRebuildSnapshot($this->realm->id);

    app(GraphRebuilder::class)->rebuild($this->realm);

    $closed = test()->graph()->run('MATCH ()-[r:RELEASED {id: $id}]->() RETURN r.valid_to AS validTo, r.closed_by_amendment AS amendment', ['id' => $label])->first();

    expect(enrichmentRebuildSnapshot($this->realm->id))->toBe($before)
        ->and($closed->get('validTo'))->not->toBeNull()
        ->and($closed->get('amendment'))->toBe($amendment->id);
});

it('replays enrichments by the time they were written among later facts', function () {
    $work = enrichmentRebuildImport($this->realm, $this->admin)['work'];
    $this->travelTo(CarbonImmutable::parse('2026-11-02T10:00:00Z'));
    enrichmentRebuildEnrich($this->realm, $work);
    $genre = test()->graph()->run('MATCH (g:Genre {name: "Electronic"}) RETURN g.id AS id')->first()->get('id');
    $this->travelTo(CarbonImmutable::parse('2026-11-03T10:00:00Z'));
    enrichmentRebuildNoteFact($this->realm, $this->admin, [
        ['label' => 'Person', 'id' => 'rb-anna', 'properties' => ['name' => 'Anna']],
        ['label' => 'Genre', 'id' => $genre, 'properties' => ['name' => 'Electronic', 'aliases' => ['Electronica']]],
    ], [['type' => 'LISTENS_TO', 'from' => 'rb-anna', 'to' => $genre]]);
    $before = enrichmentRebuildSnapshot($this->realm->id);

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(enrichmentRebuildSnapshot($this->realm->id))->toBe($before)
        ->and(implode("\n", $before['nodes']))->toContain('"created_by_enrichment"');
});

it('skips the enrichment of a work whose import batch was undone', function () {
    $import = enrichmentRebuildImport($this->realm, $this->admin);
    enrichmentRebuildEnrich($this->realm, $import['work']);
    app(ImportUndo::class)->undo($this->admin, $import['batch']);

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(enrichmentRebuildSnapshot($this->realm->id))->toBe(['nodes' => [], 'edges' => []]);
});

it('skips the enrichment of a work whose note was withdrawn', function () {
    $note = enrichmentRebuildNoteFact($this->realm, $this->admin, [
        ['label' => 'Person', 'id' => 'rb-anna', 'properties' => ['name' => 'Anna']],
        ['label' => 'Work', 'id' => 'rb-mezzanine', 'properties' => ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']]],
    ], [['type' => 'OWNS', 'from' => 'rb-anna', 'to' => 'rb-mezzanine']]);
    enrichmentRebuildEnrich($this->realm, 'rb-mezzanine');
    DB::table('notes')->where('id', $note->id)->update(['withdrawn_at' => now()]);

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(enrichmentRebuildSnapshot($this->realm->id))->toBe(['nodes' => [], 'edges' => []]);
});

it('recreates a related node whose user source is gone from the enrichment data, without the user aliases', function () {
    $work = enrichmentRebuildImport($this->realm, $this->admin)['work'];
    $note = enrichmentRebuildNoteFact($this->realm, $this->admin, [
        ['label' => 'Person', 'id' => 'rb-anna', 'properties' => ['name' => 'Anna']],
        ['label' => 'Genre', 'id' => 'rb-trip-hop', 'properties' => ['name' => 'Trip-Hop', 'aliases' => ['Bristol sound']]],
    ], [['type' => 'LISTENS_TO', 'from' => 'rb-anna', 'to' => 'rb-trip-hop']]);
    enrichmentRebuildEnrich($this->realm, $work);
    DB::table('notes')->where('id', $note->id)->update(['withdrawn_at' => now()]);

    app(GraphRebuilder::class)->rebuild($this->realm);

    $genre = test()->graph()->run('MATCH (g:Genre {id: "rb-trip-hop"})-[r:HAS_GENRE]-(:Work {id: $w}) RETURN properties(g) AS props, r.origin AS origin', ['w' => $work])->first();

    expect($genre->get('origin'))->toBe('enrichment')
        ->and($genre->get('props')->toArray())->toHaveKey('name', 'Trip-Hop')
        ->and($genre->get('props')->toArray())->not->toHaveKey('aliases');
});

it('leaves a removed enrichment out of the rebuild', function () {
    $work = enrichmentRebuildImport($this->realm, $this->admin)['work'];
    $enrichment = enrichmentRebuildEnrich($this->realm, $work);
    app(EnrichmentRemoval::class)->remove($this->admin, $enrichment);

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect(enrichmentRebuildEdgeIds($this->realm->id))->toBe([])
        ->and($counts['enrichments'])->toBe(0);
});
