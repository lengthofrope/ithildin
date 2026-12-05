<?php

use App\Graph\GraphRebuilder;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Imports\ImportBatches;
use App\Imports\ImportDecision;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ImportUndo;
use App\Imports\ProposeImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    $this->admin = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * Upload, propose and approve a small CSV into the realm.
 */
function rebuildImport(string $csv, Realm $realm, User $admin): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'rebuild');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);

    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);
    app(ImportReview::class)->approve($admin, $batch->fresh());

    return $batch->fresh();
}

/**
 * The nodes (id, labels, properties) and edges (type, endpoints, provenance without valid_from) of a realm, sorted.
 *
 * @return array{nodes: list<string>, edges: list<string>}
 */
function rebuildSnapshot(int $realmId): array
{
    $nodes = [];
    $edges = [];

    foreach (test()->graph()->run('MATCH (n {realm_id: $r}) RETURN n.id AS id, labels(n) AS labels, properties(n) AS props', ['r' => $realmId]) as $row) {
        $props = $row->get('props')->toArray();
        ksort($props);
        $nodes[] = $row->get('id').'|'.implode(',', $row->get('labels')->toArray()).'|'.json_encode($props);
    }

    foreach (test()->graph()->run('MATCH (a)-[r {realm_id: $r}]->(b) RETURN type(r) AS type, a.id AS a, b.id AS b, properties(r) AS props', ['r' => $realmId]) as $row) {
        $props = $row->get('props')->toArray();
        unset($props['valid_from']);
        ksort($props);
        $edges[] = $row->get('type').'|'.$row->get('a').'|'.$row->get('b').'|'.json_encode($props);
    }

    sort($nodes);
    sort($edges);

    return ['nodes' => $nodes, 'edges' => $edges];
}

it('leaves the same nodes and edges after manual entries and an approved import', function () {
    $entry = app(ManualEntry::class);
    $entry->addPerson($this->admin, $this->realm, 'Anna', ['Annie'], 1990);
    $entry->addFact($this->admin, $this->realm, ['label' => 'Person', 'name' => 'Bob'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Cleo'], NoteVisibility::Private);
    rebuildImport("Artist,Title,release_id\nBjork,Homogenic,1\nPJ Harvey,Rid of Me,2\n", $this->realm, $this->admin);

    $before = rebuildSnapshot($this->realm->id);
    expect($before['edges'])->not->toBeEmpty();

    $counts = app(GraphRebuilder::class)->rebuild($this->realm);

    expect(rebuildSnapshot($this->realm->id))->toBe($before)
        ->and($counts['facts'])->toBe(2)
        ->and($counts['rows'])->toBe(2);
});

it('rebuilds a graph that was lost', function () {
    app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Anna');
    $before = rebuildSnapshot($this->realm->id);

    test()->graph()->run('MATCH (n:Person) DETACH DELETE n');
    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(rebuildSnapshot($this->realm->id))->toBe($before);
});

it('does not replay the rows of an undone batch', function () {
    $batch = rebuildImport("Artist,Title,release_id\nBjork,Homogenic,1\n", $this->realm, $this->admin);
    app(ImportUndo::class)->undo($this->admin, $batch);

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(rebuildSnapshot($this->realm->id)['nodes'])->toBe([]);
});

it('keeps Note and NoteChunk nodes and leaves other realms alone', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $other, RealmRole::RealmAdmin);
    app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Anna');
    app(ManualEntry::class)->addPerson($this->admin, $other, 'Zed');
    test()->graph()->run('CREATE (:NoteChunk {id: "c1", realm_id: $r})', ['r' => $this->realm->id]);
    $otherBefore = rebuildSnapshot($other->id);
    $noteNodesBefore = test()->graph()->run('MATCH (n {realm_id: $r}) WHERE n:Note OR n:NoteChunk RETURN count(n) AS c', ['r' => $this->realm->id])->first()->get('c');

    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(rebuildSnapshot($other->id))->toBe($otherBefore);
    $kept = collect(test()->graph()->run('MATCH (n {realm_id: $r}) WHERE n:Note OR n:NoteChunk RETURN n.id AS id', ['r' => $this->realm->id]))->map(fn ($row) => $row->get('id'));
    expect($kept)->toContain('c1')->and($kept->count())->toBe($noteNodesBefore);
    expect(test()->graph()->run('MATCH (n:Person {realm_id: $r}) RETURN count(n) AS c', ['r' => $this->realm->id])->first()->get('c'))->toBe(1);
});

it('rebuilds one realm or all realms through the command and prints the counts', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $other, RealmRole::RealmAdmin);
    app(ManualEntry::class)->addPerson($this->admin, $this->realm, 'Anna');
    app(ManualEntry::class)->addPerson($this->admin, $other, 'Zed');
    test()->graph()->run('MATCH (n:Person) DETACH DELETE n');

    $this->artisan('ithildin:rebuild-graph', ['realm' => $this->realm->id])->expectsOutputToContain("{$this->realm->name}: 1 facts, 0 import rows")->assertSuccessful();
    expect(test()->graph()->run('MATCH (n:Person) RETURN n.name AS name')->first()->get('name'))->toBe('Anna');

    $this->artisan('ithildin:rebuild-graph')->assertSuccessful();
    expect(test()->graph()->run('MATCH (n:Person) RETURN count(n) AS c')->first()->get('c'))->toBe(2);
});

it('fails the command for an unknown realm', function () {
    $this->artisan('ithildin:rebuild-graph', ['realm' => 999999])->assertFailed();
});

it('leaves the graph as it was when a replayed write is refused', function () {
    $entry = app(ManualEntry::class);
    $anna = $entry->addPerson($this->admin, $this->realm, 'Anna');
    $entry->addFact($this->admin, $this->realm, $anna->payload['nodes'][0]['id'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Cleo']);
    $anna->delete();
    $before = rebuildSnapshot($this->realm->id);

    expect(fn () => app(GraphRebuilder::class)->rebuild($this->realm))->toThrow(GraphWriteRefused::class);

    expect(rebuildSnapshot($this->realm->id))->toBe($before);
});

it('keeps the original valid_from of replayed import edges', function () {
    $batch = rebuildImport("Artist,Title,release_id\nBjork,Homogenic,1\n", $this->realm, $this->admin);
    $validFrom = fn () => test()->graph()->run('MATCH ()-[r:MADE {import_batch_id: $b}]->() RETURN toString(r.valid_from) AS v', ['b' => $batch->id])->first()->get('v');
    $written = $batch->rows()->first()->updated_at;

    $this->travel(2)->days();
    app(GraphRebuilder::class)->rebuild($this->realm);

    expect(substr($validFrom(), 0, 10))->toBe($written->format('Y-m-d'));
});

it('fails the command for a realm argument that is not a number, without querying it', function () {
    $this->artisan('ithildin:rebuild-graph', ['realm' => 'abc'])->expectsOutputToContain('Realm abc does not exist.')->assertFailed();
});

/**
 * Upload and propose a CSV with the artist conflict mapping, leaving the batch in review.
 */
function rebuildConflictBatch(string $csv, Realm $realm, User $admin): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'rebuild');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);

    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['artist_id' => 'Artist.external_ids.discogs', 'Artist' => 'Artist.name', 'Title' => 'Work.title'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'check_labels' => ['Artist'],
    ]);

    return $batch->fresh();
}

it('rebuilds a pick of a node whose creating batch was undone and lets the picking batch undo remove it', function () {
    $a = rebuildConflictBatch("artist_id,Artist,Title\n501,Nova,Night Signals\n502,Nova,Lunar Static\n", $this->realm, $this->admin);
    app(ImportReview::class)->approve($this->admin, $a);
    $x = ImportProposer::nodeId($this->realm->id, 'Artist', 'discogs:501');

    $b = rebuildConflictBatch("artist_id,Artist,Title\n,Nova,Daybreak Tapes\n", $this->realm, $this->admin);
    app(ImportReview::class)->decide($this->admin, $b, 'Artist|name:nova', ImportDecision::pick($x));
    app(ImportReview::class)->approve($this->admin, $b);
    app(ImportUndo::class)->undo($this->admin, $a->fresh());

    app(GraphRebuilder::class)->rebuild($this->realm);

    $recreated = test()->graph()->run('MATCH (a:Artist {id: $id})-[:MADE]->(w:Work) RETURN a.name AS name, a.created_by_batch AS batch, w.title AS title', ['id' => $x])->map(fn ($row) => $row->toArray())->toArray();
    expect($recreated)->toBe([['name' => 'Nova', 'batch' => $b->id, 'title' => 'Daybreak Tapes']]);

    app(ImportUndo::class)->undo($this->admin, $b->fresh());

    expect(rebuildSnapshot($this->realm->id)['nodes'])->toBe([]);
});
