<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\ManualEntry;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Imports\ImportBatches;
use App\Imports\ImportReview;
use App\Imports\ProposeImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

const EDGE_ID_NOTE = '0193a6f0-0000-7000-8000-0000000000e1';

/**
 * A write from the note or import row with a person who likes an artist, the relationship named by the given type.
 */
function likesWrite(Provenance $provenance, string $type = 'LIKES', int $realmId = 7): GraphWrite
{
    return new GraphWrite(
        realmId: $realmId,
        provenance: $provenance,
        nodes: [new NodeWrite('Person', 'p-1', ['name' => 'Bas']), new NodeWrite('Artist', 'a-1', ['name' => 'Portishead'])],
        edges: [new EdgeWrite($type, 'p-1', 'a-1')],
    );
}

/**
 * A provenance from the test note, or from row 11 of batch 3 when a row is asked for.
 */
function edgeIdProvenance(bool $row = false, ?string $validFrom = null): Provenance
{
    return $row
        ? new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3, validFrom: $validFrom ? CarbonImmutable::parse($validFrom) : null)
        : new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: EDGE_ID_NOTE, validFrom: $validFrom ? CarbonImmutable::parse($validFrom) : null);
}

/**
 * The ids of the LIKES edges in the test graph.
 *
 * @return list<string|null>
 */
function likesIds(): array
{
    return collect(test()->graph()->run('MATCH ()-[r:LIKES]->() RETURN r.id AS id ORDER BY id'))->map(fn ($row) => $row->get('id'))->all();
}

it('gives an edge the uuid5 of realm, source kind, source id, canonical type and endpoints', function () {
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance()));

    expect(likesIds())->toBe([Uuid::uuid5(EdgeWrite::ID_NAMESPACE, '7|note|'.EDGE_ID_NOTE.'|LIKES|p-1|a-1')->toString()]);
});

it('writes one edge when the same source is written twice, even through a synonym', function () {
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance()));
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance(), 'LOVES'));

    expect(likesIds())->toHaveCount(1);
});

it('keeps the first provenance when the same source is written again', function () {
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance(validFrom: '2026-01-01T00:00:00Z')));
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance(validFrom: '2026-06-01T00:00:00Z')));

    $validFrom = test()->graph()->run('MATCH ()-[r:LIKES]->() RETURN toString(r.valid_from) AS v')->first()->get('v');

    expect($validFrom)->toStartWith('2026-01-01');
});

it('gives different edges to different sources and realms', function () {
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance()));
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance(row: true)));

    expect(likesIds())->toHaveCount(2)
        ->and(likesIds())->toContain(Uuid::uuid5(EdgeWrite::ID_NAMESPACE, '7|row|11|LIKES|p-1|a-1')->toString());
});

it('gives the MENTIONED_IN edges of a note-sourced write ids', function () {
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance()));
    app(GraphWriter::class)->write(likesWrite(edgeIdProvenance()));

    $ids = collect(test()->graph()->run('MATCH ()-[m:MENTIONED_IN]->() RETURN m.id AS id'))->map(fn ($row) => $row->get('id'));

    expect($ids)->toHaveCount(2)
        ->and($ids->filter()->unique())->toHaveCount(2);
});

it('gives ids to the edges of manual facts and approved import rows', function () {
    Storage::fake('local');
    $admin = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);

    app(ManualEntry::class)->addFact($admin, $realm, ['label' => 'Person', 'name' => 'Bob'], 'PARENT_OF', ['label' => 'Person', 'name' => 'Cleo']);

    $path = tempnam(sys_get_temp_dir(), 'edgeid');
    file_put_contents($path, "Artist,Title\nBjork,Homogenic\n");
    $batch = app(ImportBatches::class)->upload($admin, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['Artist' => 'Artist.name', 'Title' => 'Work.title'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);
    app(ImportReview::class)->approve($admin, $batch->fresh());

    $missing = test()->graph()->run('MATCH ()-[r {realm_id: $r}]->() WHERE r.id IS NULL RETURN count(r) AS c', ['r' => $realm->id])->first()->get('c');
    $typed = test()->graph()->run('MATCH ()-[r {realm_id: $r}]->() WHERE type(r) IN ["PARENT_OF", "MADE"] RETURN count(r) AS c', ['r' => $realm->id])->first()->get('c');

    expect($missing)->toBe(0)->and($typed)->toBe(2);
});
