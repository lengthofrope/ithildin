<?php

use App\Graph\EdgeWrite;
use App\Graph\EntitiesWritten;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Event::fake([EntitiesWritten::class]);
});

/**
 * A user write into the realm from import row $rowId by author 5: person $personId owns work $workId.
 */
function userWrite(int $realmId, string $personId, string $workId, int $rowId = 11, array $skipWhenMissing = []): GraphWrite
{
    return new GraphWrite(
        realmId: $realmId,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: $rowId, importBatchId: 3),
        nodes: [new NodeWrite('Person', $personId, ['name' => $personId]), new NodeWrite('Work', $workId, ['title' => $workId])],
        edges: [new EdgeWrite('OWNS', $personId, $workId)],
        skipWhenMissing: $skipWhenMissing,
    );
}

/**
 * An enrichment write into realm 7: genre g-1 for work w-1.
 */
function enrichmentGenreWrite(): GraphWrite
{
    return new GraphWrite(
        realmId: 7,
        provenance: new Provenance(
            authorId: 5,
            visibility: NoteVisibility::Shared,
            origin: 'enrichment',
            enrichmentId: 21,
            enrichmentSource: 'discogs',
            externalId: '249504',
            enrichedNodeId: 'w-1',
        ),
        nodes: [new NodeWrite('Genre', 'g-1', ['name' => 'Trip Hop'], createOnly: true)],
        edges: [new EdgeWrite('HAS_GENRE', 'w-1', 'g-1')],
    );
}

it('announces one event per realm with the author and the touched node ids of its user writes', function () {
    app(GraphWriter::class)->writeAll([
        userWrite(7, 'p-1', 'w-1'),
        userWrite(7, 'p-1', 'w-2', rowId: 12),
        userWrite(8, 'p-8', 'w-8', rowId: 13),
    ]);

    Event::assertDispatchedTimes(EntitiesWritten::class, 2);
    Event::assertDispatched(EntitiesWritten::class, fn (EntitiesWritten $event) => $event->realmId === 7
        && $event->authorId === 5
        && $event->nodeIds === ['p-1', 'w-1', 'w-2']);
    Event::assertDispatched(EntitiesWritten::class, fn (EntitiesWritten $event) => $event->realmId === 8
        && $event->nodeIds === ['p-8', 'w-8']);
});

it('announces nothing for an enrichment write', function () {
    app(GraphWriter::class)->write(userWrite(7, 'p-1', 'w-1'));
    Event::fake([EntitiesWritten::class]);

    app(GraphWriter::class)->write(enrichmentGenreWrite());

    Event::assertNotDispatched(EntitiesWritten::class);
});

it('leaves the ids of a skipped write out', function () {
    app(GraphWriter::class)->writeAll([
        userWrite(7, 'p-1', 'w-1'),
        userWrite(7, 'p-2', 'w-2', rowId: 12, skipWhenMissing: ['w-gone']),
    ]);

    Event::assertDispatched(EntitiesWritten::class, fn (EntitiesWritten $event) => $event->nodeIds === ['p-1', 'w-1']);
});

it('announces nothing when the writes are rolled back', function () {
    expect(fn () => app(GraphWriter::class)->writeAll([
        userWrite(7, 'p-1', 'w-1'),
        new GraphWrite(
            realmId: 7,
            provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 12, importBatchId: 3),
            edges: [new EdgeWrite('OWNS', 'p-1', 'w-missing')],
        ),
    ]))->toThrow(GraphWriteRefused::class);

    Event::assertNotDispatched(EntitiesWritten::class);
});

it('announces nothing for a replay', function () {
    app(GraphWriter::class)->writeAll([userWrite(7, 'p-1', 'w-1')], replay: true);

    Event::assertNotDispatched(EntitiesWritten::class);
});

it('announces nothing when the graph is rebuilt', function () {
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::RealmAdmin);
    app(ManualEntry::class)->addFact($user, $realm, ['label' => 'Person', 'name' => 'Bob'], 'LIKES', ['label' => 'Work', 'name' => 'Mezzanine']);
    Event::assertDispatched(EntitiesWritten::class, fn (EntitiesWritten $event) => $event->realmId === $realm->id && $event->authorId === $user->id);
    Event::fake([EntitiesWritten::class]);

    app(GraphRebuilder::class)->rebuild($realm);

    Event::assertNotDispatched(EntitiesWritten::class);
});
