<?php

use App\Graph\GraphRebuilder;
use App\Graph\ManualEntry;
use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportMapping;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ImportUndo;
use App\Imports\InvalidImportMapping;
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

/**
 * A mapping with a fixed collection node as given.
 *
 * @param array<string, string> $fixed
 */
function fixedNodeMapping(array $fixed): array
{
    return [
        'columns' => ['Title' => 'Work.title'],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => $fixed]],
    ];
}

it('keeps the id of a fixed node picked from the graph', function () {
    $mapping = ImportMapping::fromArray(fixedNodeMapping(['label' => 'Collection', 'id' => 'node-1', 'name' => 'Vinyl']));

    expect($mapping->constants()[0]['to'])->toBe(['label' => 'Collection', 'id' => 'node-1', 'name' => 'Vinyl'])
        ->and(ImportMapping::fromArray($mapping->toArray())->constants())->toBe($mapping->constants());
});

it('still takes a fixed node by name', function () {
    $mapping = ImportMapping::fromArray(fixedNodeMapping(['label' => 'Collection', 'name' => ' Vinyl ']));

    expect($mapping->constants()[0]['to'])->toBe(['label' => 'Collection', 'name' => 'Vinyl']);
});

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::Contributor);
});

/**
 * Propose a one row batch of the realm with the fixed collection as given.
 *
 * @param array<string, string> $fixed
 */
function proposeWithFixed(array $fixed, Realm $realm, User $user): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'fixed');
    file_put_contents($path, "Title\nNight Signals\n");
    $batch = app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
    app(ImportProposer::class)->propose($batch, ImportMapping::fromArray(fixedNodeMapping($fixed)));

    return $batch;
}

/**
 * A shared collection node of the realm owned by an edge, created through manual entry.
 */
function existingCollection(User $user, Realm $realm, string $name, NoteVisibility $visibility = NoteVisibility::Shared): string
{
    app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Work', 'name' => 'Seed'], 'PART_OF', ['label' => 'Collection', 'name' => $name], $visibility);

    return test()->graph()->run('MATCH (c:Collection {name: $name}) RETURN c.id AS id', ['name' => $name])->first()->get('id');
}

it('proposes the picked node itself as a create-only snapshot', function () {
    $id = existingCollection($this->user, $this->realm, 'Vinyl');

    $batch = proposeWithFixed(['label' => 'Collection', 'id' => $id, 'name' => 'Old name'], $this->realm, $this->user);
    $proposal = $batch->rows()->first()->proposal;
    $collection = collect($proposal['nodes'])->firstWhere('label', 'Collection');

    expect($collection)->toMatchArray(['id' => $id, 'match' => 'matched', 'create_only' => true, 'properties' => ['name' => 'Vinyl']])
        ->and($proposal['edges'][0]['to'])->toBe($id);
});

it('fails the batch with the reason when the node is gone, of another label, of another realm or not visible', function (string $case) {
    $other = User::factory()->create();
    $otherRealm = Realm::factory()->create();
    app(MembershipManager::class)->add($other, $otherRealm, RealmRole::Contributor);
    app(MembershipManager::class)->add($other, $this->realm, RealmRole::Contributor);

    $fixed = match ($case) {
        'unknown id' => ['label' => 'Collection', 'id' => 'nothing', 'name' => 'Vinyl'],
        'other label' => ['label' => 'Collection', 'id' => (function () {
            existingCollection($this->user, $this->realm, 'Vinyl');

            return $this->graph()->run('MATCH (w:Work) RETURN w.id AS id')->first()->get('id');
        })(), 'name' => 'Vinyl'],
        'other realm' => ['label' => 'Collection', 'id' => existingCollection($other, $otherRealm, 'Vinyl'), 'name' => 'Vinyl'],
        'private of another member' => ['label' => 'Collection', 'id' => existingCollection($other, $this->realm, 'Vinyl', NoteVisibility::Private), 'name' => 'Vinyl'],
    };

    expect(fn () => proposeWithFixed($fixed, $this->realm, $this->user))->toThrow(InvalidImportMapping::class, 'Fixed Collection node');
})->with(['unknown id', 'other label', 'other realm', 'private of another member']);

/**
 * Upload the one row CSV, propose it with the fixed collection as given and approve it, writing the graph.
 *
 * @param array<string, string> $fixed
 */
function approveWithFixed(array $fixed, Realm $realm, User $user, string $title): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'fixed');
    file_put_contents($path, "Title\n{$title}\n");
    $batch = app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
    ProposeImportBatch::dispatch($batch->id, ImportMapping::fromArray(fixedNodeMapping($fixed))->toArray());
    app(ImportReview::class)->approve($user, $batch->fresh());

    return $batch->fresh();
}

it('leaves the picked node as it is when it was renamed after the proposal', function () {
    $this->user->forceFill(['is_global_admin' => true])->save();
    $id = existingCollection($this->user, $this->realm, 'Vinyl');
    $batch = proposeWithFixed(['label' => 'Collection', 'id' => $id, 'name' => 'Vinyl'], $this->realm, $this->user);
    $this->graph()->run('MATCH (c:Collection {id: $id}) SET c.name = "Vinyl renamed"', ['id' => $id]);

    $batch->update(['status' => ImportBatchStatus::Review]);
    app(ImportReview::class)->approve($this->user, $batch->fresh());

    expect($this->graph()->run('MATCH (c:Collection {id: $id}) RETURN c.name AS name', ['id' => $id])->first()->get('name'))->toBe('Vinyl renamed');
});

it('recreates the picked node from its snapshot in a rebuild after the batch that created it was undone', function () {
    $this->user->forceFill(['is_global_admin' => true])->save();
    $creating = approveWithFixed(['label' => 'Collection', 'name' => 'Vinyl'], $this->realm, $this->user, 'First');
    $id = $this->graph()->run('MATCH (c:Collection {name: "Vinyl"}) RETURN c.id AS id')->first()->get('id');
    approveWithFixed(['label' => 'Collection', 'id' => $id, 'name' => 'Vinyl'], $this->realm, $this->user, 'Second');

    app(ImportUndo::class)->undo($this->user, $creating);
    app(GraphRebuilder::class)->rebuild($this->realm);

    expect($this->graph()->run('MATCH (:Work {title: "Second"})-[:PART_OF]->(c:Collection {id: $id}) RETURN c.name AS name', ['id' => $id])->first()->get('name'))->toBe('Vinyl');
});
