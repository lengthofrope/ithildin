<?php

use App\Graph\ManualEntry;
use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ImportReviewRefused;
use App\Imports\ImportRowStatus;
use App\Imports\ImportUndo;
use App\Imports\ProposeImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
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
 * Upload the CSV contents into the realm, propose them with the record mapping and approve the batch.
 */
function undoImport(string $csv, Realm $realm, User $admin): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'undo');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);

    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Vinyl collection']]],
    ]);
    app(ImportReview::class)->approve($admin, $batch->fresh());

    return $batch->fresh();
}

/**
 * The nodes of the graph as "Label:name" and its edges as "TYPE:from name->to name", sorted.
 *
 * @return array{nodes: list<string>, edges: list<string>}
 */
function undoGraph(): array
{
    $nodes = [];
    $edges = [];

    foreach (test()->graph()->run('MATCH (n) RETURN labels(n)[0] + ":" + coalesce(n.name, n.title, n.id) AS node ORDER BY node') as $row) {
        $nodes[] = $row->get('node');
    }

    foreach (test()->graph()->run('MATCH (a)-[r]->(b) RETURN type(r) + ":" + coalesce(a.name, a.title, a.id) + "->" + coalesce(b.name, b.title, b.id) AS edge ORDER BY edge') as $row) {
        $edges[] = $row->get('edge');
    }

    return ['nodes' => $nodes, 'edges' => $edges];
}

it('removes the batch edges and the nodes it created, and marks the batch and its rows undone', function () {
    $batch = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\nNova,Night Signals,100007\nNova,,100008\n", $this->realm, $this->admin);

    app(ImportUndo::class)->undo($this->admin, $batch);

    expect(undoGraph())->toBe(['nodes' => [], 'edges' => []])
        ->and($batch->fresh()->status)->toBe(ImportBatchStatus::Undone)
        ->and($batch->rows()->orderBy('row_number')->pluck('status')->all())->toBe([ImportRowStatus::Undone, ImportRowStatus::Duplicate, ImportRowStatus::Skipped]);
});

it('keeps a node the batch created that another batch also links, and leaves the other batch alone', function () {
    $first = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    undoImport("Artist,Title,release_id\nNova,Daybreak Tapes,100023\n", $this->realm, $this->admin);

    app(ImportUndo::class)->undo($this->admin, $first);

    expect(undoGraph())->toBe([
        'nodes' => ['Artist:Nova', 'Collection:Vinyl collection', 'Work:Daybreak Tapes'],
        'edges' => ['MADE:Nova->Daybreak Tapes', 'PART_OF:Daybreak Tapes->Vinyl collection'],
    ]);
});

it('keeps a node the batch created that a manual note later linked', function () {
    $batch = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $nova = ImportProposer::nodeId($this->realm->id, 'Artist', 'name:nova');
    app(ManualEntry::class)->addFact($this->admin, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', $nova);

    app(ImportUndo::class)->undo($this->admin, $batch);

    $graph = undoGraph();

    expect(array_values(array_filter($graph['nodes'], fn (string $node) => ! str_starts_with($node, 'Note'))))->toBe(['Artist:Nova', 'Person:Bas'])
        ->and($graph['edges'])->toContain('LIKES:Bas->Nova')
        ->and(array_filter($graph['edges'], fn (string $edge) => str_starts_with($edge, 'MADE') || str_starts_with($edge, 'PART_OF')))->toBe([]);
});

it('leaves other realms alone', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->admin, $other, RealmRole::RealmAdmin);
    $batch = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $other, $this->admin);

    app(ImportUndo::class)->undo($this->admin, $batch);

    expect(undoGraph()['edges'])->toHaveCount(2)
        ->and($this->graph()->run('MATCH (n) WHERE n.realm_id <> $realmId RETURN count(n) AS c', ['realmId' => $other->id])->first()->get('c'))->toBe(0);
});

it('lets the rows of an undone batch count as new again', function () {
    $batch = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    app(ImportUndo::class)->undo($this->admin, $batch);

    $again = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);

    expect($again->counts)->toBe(['new' => 3, 'matched' => 0, 'conflict' => 0, 'duplicate' => 0, 'skipped' => 0])
        ->and(undoGraph()['edges'])->toHaveCount(2);
});

it('refuses to undo a batch that is not done', function (ImportBatchStatus $status) {
    $batch = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $batch->update(['status' => $status]);

    expect(fn () => app(ImportUndo::class)->undo($this->admin, $batch))->toThrow(ImportReviewRefused::class);

    expect($batch->fresh()->status)->toBe($status)
        ->and(undoGraph()['edges'])->toHaveCount(2);
})->with([ImportBatchStatus::Review, ImportBatchStatus::Writing, ImportBatchStatus::Failed, ImportBatchStatus::Undone]);

it('lets only realm admins and global admins undo', function () {
    $batch = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $contributor = User::factory()->create();
    app(MembershipManager::class)->add($contributor, $this->realm, RealmRole::Contributor);

    expect(fn () => app(ImportUndo::class)->undo($contributor, $batch))->toThrow(AuthorizationException::class);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Done)
        ->and(undoGraph()['edges'])->toHaveCount(2);
});

it('removes a node of an earlier undone batch once the batch that still linked it is undone', function () {
    $first = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $second = undoImport("Artist,Title,release_id\nNova,Daybreak Tapes,100023\n", $this->realm, $this->admin);

    app(ImportUndo::class)->undo($this->admin, $first);
    app(ImportUndo::class)->undo($this->admin, $second);

    expect(undoGraph())->toBe(['nodes' => [], 'edges' => []]);
});

it('keeps a node of an earlier undone batch while a done batch still links it', function () {
    $first = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);
    $second = undoImport("Artist,Title,release_id\nNova,Daybreak Tapes,100023\n", $this->realm, $this->admin);
    undoImport("Artist,Title,release_id\nNova,Low Tide,100042\n", $this->realm, $this->admin);

    app(ImportUndo::class)->undo($this->admin, $first);
    app(ImportUndo::class)->undo($this->admin, $second);

    expect(undoGraph())->toBe([
        'nodes' => ['Artist:Nova', 'Collection:Vinyl collection', 'Work:Low Tide'],
        'edges' => ['MADE:Nova->Low Tide', 'PART_OF:Low Tide->Vinyl collection'],
    ]);
});

it('sweeps an edgeless node left by a failed batch of the realm, but not one of another realm', function () {
    $failed = ImportBatch::factory()->create(['realm_id' => $this->realm->id, 'uploader_id' => $this->admin->id, 'status' => ImportBatchStatus::Failed]);
    $other = Realm::factory()->create();
    $otherUndone = ImportBatch::factory()->create(['realm_id' => $other->id, 'uploader_id' => $this->admin->id, 'status' => ImportBatchStatus::Undone]);
    $this->graph()->run('CREATE (:Artist {id: "left-by-failed", name: "Echo", realm_id: $realmId, created_by_batch: $batchId})', ['realmId' => $this->realm->id, 'batchId' => $failed->id]);
    $this->graph()->run('CREATE (:Artist {id: "other-realm", name: "Echo", realm_id: $realmId, created_by_batch: $batchId})', ['realmId' => $other->id, 'batchId' => $otherUndone->id]);
    $this->graph()->run('CREATE (:Artist {id: "other-realm-same-batch-id", name: "Echo", realm_id: $realmId, created_by_batch: $batchId})', ['realmId' => $other->id, 'batchId' => $failed->id]);
    $batch = undoImport("Artist,Title,release_id\nNova,Night Signals,100007\n", $this->realm, $this->admin);

    app(ImportUndo::class)->undo($this->admin, $batch);

    expect(array_column(iterator_to_array($this->graph()->run('MATCH (n) RETURN n.id AS id ORDER BY id')->map(fn ($row) => ['id' => $row->get('id')])), 'id'))
        ->toBe(['other-realm', 'other-realm-same-batch-id']);
});
