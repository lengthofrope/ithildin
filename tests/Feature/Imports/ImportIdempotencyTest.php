<?php

use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportReview;
use App\Imports\ImportRowStatus;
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
 * Upload the CSV contents into the realm, propose them with the Discogs mapping and approve the batch.
 */
function idempotentImport(string $csv, Realm $realm, User $admin): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'idempotent');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'discogs.csv', null, null, true), NoteVisibility::Shared);

    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title', 'Released' => 'Work.year', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Vinyl collection']]],
    ]);
    app(ImportReview::class)->approve($admin, $batch->fresh());

    return $batch->fresh();
}

/**
 * The Discogs fixture export.
 */
function idempotentFixture(): string
{
    return file_get_contents(base_path('tests/Fixtures/imports/discogs-collection.csv'));
}

/**
 * The nodes of the graph as "Label:name" and its edges as "TYPE:from name->to name", sorted.
 *
 * @return array{nodes: list<string>, edges: list<string>}
 */
function idempotentGraph(): array
{
    $nodes = [];
    $edges = [];

    foreach (test()->graph()->run('MATCH (n) RETURN labels(n)[0] + ":" + coalesce(n.name, n.title) AS node ORDER BY node') as $row) {
        $nodes[] = $row->get('node');
    }

    foreach (test()->graph()->run('MATCH (a)-[r]->(b) RETURN type(r) + ":" + coalesce(a.name, a.title) + "->" + coalesce(b.name, b.title) AS edge ORDER BY edge') as $row) {
        $edges[] = $row->get('edge');
    }

    return ['nodes' => $nodes, 'edges' => $edges];
}

it('adds nothing when the same export is imported again after approval', function () {
    idempotentImport(idempotentFixture(), $this->realm, $this->admin);
    $before = idempotentGraph();

    $again = idempotentImport(idempotentFixture(), $this->realm, $this->admin);

    expect(idempotentGraph())->toBe($before)
        ->and($again->status)->toBe(ImportBatchStatus::Done)
        ->and($again->counts)->toBe(['new' => 0, 'matched' => 0, 'conflict' => 0, 'duplicate' => 39, 'skipped' => 1])
        ->and($again->rows()->where('status', ImportRowStatus::Written->value)->count())->toBe(0);
});

it('adds exactly the items of the 3 extra rows of a longer export', function () {
    idempotentImport(idempotentFixture(), $this->realm, $this->admin);
    $before = idempotentGraph();
    $extra = "CAT-2001,Nova,\"Afterglow\",Merge,LP,5,2001,200001,Vinyl,\"2026-02-01 10:00:00\",,,\n"
        ."CAT-2002,\"Quiet Harbour\",\"First Light\",Merge,LP,4,2002,200002,Vinyl,\"2026-02-02 10:00:00\",,,\n"
        ."CAT-2003,\"Quiet Harbour\",\"Second Tide\",Merge,LP,3,2003,200003,Vinyl,\"2026-02-03 10:00:00\",,,\n";

    $longer = idempotentImport(rtrim(idempotentFixture(), "\n")."\n".$extra, $this->realm, $this->admin);

    $after = idempotentGraph();

    expect(array_values(array_diff($after['nodes'], $before['nodes'])))->toBe(['Artist:Quiet Harbour', 'Work:Afterglow', 'Work:First Light', 'Work:Second Tide'])
        ->and(count($after['nodes']) - count($before['nodes']))->toBe(4)
        ->and(count($after['edges']) - count($before['edges']))->toBe(6)
        ->and(array_values(array_diff($after['edges'], $before['edges'])))->toBe([
            'MADE:Nova->Afterglow',
            'MADE:Quiet Harbour->First Light',
            'MADE:Quiet Harbour->Second Tide',
            'PART_OF:Afterglow->Vinyl collection',
            'PART_OF:First Light->Vinyl collection',
            'PART_OF:Second Tide->Vinyl collection',
        ])
        ->and($longer->rows()->where('status', ImportRowStatus::Written->value)->count())->toBe(3);
});
