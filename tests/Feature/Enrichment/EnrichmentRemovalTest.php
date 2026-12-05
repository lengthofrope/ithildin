<?php

use App\Enrichment\EnrichEntity;
use App\Enrichment\Enricher;
use App\Enrichment\EnrichmentChangeRefused;
use App\Enrichment\EnrichmentRemoval;
use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use App\Graph\EdgeWrite;
use App\Graph\EntitiesWritten;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Enrichment;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Event::fake([EntitiesWritten::class]);
    Http::fake([
        'api.discogs.com/releases/1234' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/enrichment/discogs/release-mezzanine.json')), true)),
        'api.discogs.com/releases/5678' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/enrichment/discogs/release-blue-lines.json')), true)),
    ]);

    $this->globalAdmin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->globalAdmin);
    $settings->setKey($this->globalAdmin, EnrichmentSource::Discogs, 'discogs-secret-4444');
    $settings->enableSource($this->globalAdmin, EnrichmentSource::Discogs);

    $this->realm = Realm::factory()->create();
    $this->realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($this->realmAdmin, $this->realm, RealmRole::RealmAdmin);
});

/**
 * Write a work with a Discogs release id from an import row into the realm, owned by the realm's person rp-{realm id}.
 */
function removalWork(Realm $realm, string $id, string $title, string $releaseId): void
{
    $person = "rp-{$realm->id}";

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 21, importBatchId: 7),
        nodes: [new NodeWrite('Person', $person, ['name' => 'Bas']), new NodeWrite('Work', $id, ['title' => $title, 'external_ids' => ["discogs:{$releaseId}"]])],
        edges: [new EdgeWrite('OWNS', $person, $id)],
    ));
}

/**
 * Enrich the work from the Discogs release and return the done row.
 */
function removalEnrich(Realm $realm, string $workId, string $releaseId): Enrichment
{
    $enrichment = Enrichment::create(['realm_id' => $realm->id, 'node_id' => $workId, 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => $releaseId]);
    app(Enricher::class)->enrich($enrichment);

    return $enrichment->fresh();
}

/**
 * The id of the node of the label with that name in the realm.
 */
function removalNode(Realm $realm, string $label, string $name): string
{
    return test()->graph()->run("MATCH (n:`{$label}` {realm_id: \$r, name: \$name}) RETURN n.id AS id", ['r' => $realm->id, 'name' => $name])->first()->get('id');
}

/**
 * The names of the realm's nodes of the label, sorted.
 *
 * @return list<string>
 */
function removalNames(Realm $realm, string $label): array
{
    return test()->graph()->run("MATCH (n:`{$label}` {realm_id: \$r}) RETURN n.name AS name ORDER BY name", ['r' => $realm->id])->map(fn ($row) => $row->get('name'))->toArray();
}

/**
 * The number of edges of the enrichment.
 */
function removalEdgeCount(Enrichment $enrichment): int
{
    return test()->graph()->run('MATCH ()-[r {enrichment_id: $id}]->() RETURN count(r) AS c', ['id' => $enrichment->id])->first()->get('c');
}

it('deletes the edges of the enrichment and the nodes it created that nothing else holds', function () {
    removalWork($this->realm, 'rw-1', 'Mezzanine', '1234');
    $enrichment = removalEnrich($this->realm, 'rw-1', '1234');
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->realmAdmin->id]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $this->realmAdmin->id, visibility: NoteVisibility::Shared, sourceNoteId: $note->id),
        edges: [new EdgeWrite('LISTENS_TO', "rp-{$this->realm->id}", removalNode($this->realm, 'Genre', 'Electronic'))],
    ));
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 22, importBatchId: 7),
        edges: [new EdgeWrite('MADE', removalNode($this->realm, 'Artist', 'Massive Attack'), 'rw-1')],
    ));

    app(EnrichmentRemoval::class)->remove($this->realmAdmin, $enrichment);

    expect(removalEdgeCount($enrichment))->toBe(0)
        ->and(removalNames($this->realm, 'Genre'))->toBe(['Electronic'])
        ->and(removalNames($this->realm, 'Organization'))->toBe([])
        ->and(removalNames($this->realm, 'Artist'))->toBe(['Massive Attack'])
        ->and(test()->graph()->run('MATCH (n {realm_id: $r}) WHERE n.id IN [$p, "rw-1"] RETURN count(n) AS c', ['r' => $this->realm->id, 'p' => "rp-{$this->realm->id}"])->first()->get('c'))->toBe(2);
});

it('keeps a node another enrichment holds and sweeps it once that enrichment is removed too', function () {
    removalWork($this->realm, 'rw-1', 'Mezzanine', '1234');
    removalWork($this->realm, 'rw-2', 'Blue Lines', '5678');
    $mezzanine = removalEnrich($this->realm, 'rw-1', '1234');
    $blueLines = removalEnrich($this->realm, 'rw-2', '5678');

    app(EnrichmentRemoval::class)->remove($this->realmAdmin, $mezzanine);

    expect(removalNames($this->realm, 'Organization'))->toBe(['Virgin'])
        ->and(removalNames($this->realm, 'Genre'))->toBe(['Downtempo', 'Electronic'])
        ->and(removalEdgeCount($blueLines))->toBe(4);

    app(EnrichmentRemoval::class)->remove($this->globalAdmin, $blueLines);

    expect(removalNames($this->realm, 'Organization'))->toBe([])
        ->and(removalNames($this->realm, 'Genre'))->toBe([])
        ->and(removalNames($this->realm, 'Artist'))->toBe([]);
});

it('marks the enrichment removed, by whom and when', function () {
    $this->freezeTime();
    removalWork($this->realm, 'rw-1', 'Mezzanine', '1234');
    $enrichment = removalEnrich($this->realm, 'rw-1', '1234');

    app(EnrichmentRemoval::class)->remove($this->realmAdmin, $enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Removed)
        ->and($enrichment->fresh()->removed_by)->toBe($this->realmAdmin->id)
        ->and($enrichment->fresh()->removed_at->getTimestamp())->toBe(now()->getTimestamp())
        ->and(removalEdgeCount($enrichment))->toBe(0);
});

it('keeps who removed the enrichment first and when when it is removed again', function () {
    $this->travelTo('2026-12-01 10:00:00');
    removalWork($this->realm, 'rw-1', 'Mezzanine', '1234');
    $enrichment = removalEnrich($this->realm, 'rw-1', '1234');
    app(EnrichmentRemoval::class)->remove($this->realmAdmin, $enrichment);
    $this->travelTo('2026-12-02 10:00:00');

    app(EnrichmentRemoval::class)->remove($this->globalAdmin, $enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Removed)
        ->and($enrichment->fresh()->removed_by)->toBe($this->realmAdmin->id)
        ->and($enrichment->fresh()->removed_at->format('Y-m-d H:i:s'))->toBe('2026-12-01 10:00:00');
});

it('leaves the enrichment nodes of another realm alone', function () {
    $other = Realm::factory()->create();
    removalWork($this->realm, 'rw-1', 'Mezzanine', '1234');
    removalWork($other, 'ow-1', 'Mezzanine', '1234');
    $enrichment = removalEnrich($this->realm, 'rw-1', '1234');
    $elsewhere = removalEnrich($other, 'ow-1', '1234');

    app(EnrichmentRemoval::class)->remove($this->realmAdmin, $enrichment);

    expect(removalEdgeCount($elsewhere))->toBe(4)
        ->and(removalNames($other, 'Genre'))->toBe(['Electronic', 'Trip-Hop']);
});

it('refuses a member who is not a realm admin, and a realm admin of another realm', function (string $who) {
    removalWork($this->realm, 'rw-1', 'Mezzanine', '1234');
    $enrichment = removalEnrich($this->realm, 'rw-1', '1234');
    $user = User::factory()->create();

    if ($who === 'contributor') {
        app(MembershipManager::class)->add($user, $this->realm, RealmRole::Contributor);
    } else {
        app(MembershipManager::class)->add($user, Realm::factory()->create(), RealmRole::RealmAdmin);
    }

    try {
        app(EnrichmentRemoval::class)->remove($user, $enrichment);
        $this->fail('The removal was not refused.');
    } catch (AuthorizationException) {
        expect(removalEdgeCount($enrichment))->toBe(4)
            ->and($enrichment->fresh()->status)->toBe(EnrichmentStatus::Done);
    }
})->with(['contributor', 'admin elsewhere']);

it('refuses to remove an enrichment that is running', function () {
    $enrichment = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'rw-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234', 'status' => EnrichmentStatus::Running]);

    app(EnrichmentRemoval::class)->remove($this->realmAdmin, $enrichment);
})->throws(EnrichmentChangeRefused::class);

it('queues a removed, failed, not found or skipped enrichment again and dispatches its job', function (EnrichmentStatus $status) {
    Queue::fake();
    $enrichment = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'rw-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234', 'status' => $status, 'reason' => 'timeout', 'attempts' => 3, 'removed_at' => now(), 'removed_by' => $this->realmAdmin->id, 'written_at' => '2026-11-01 10:00:00']);

    app(EnrichmentRemoval::class)->reenrich($this->realmAdmin, $enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Queued)
        ->and($enrichment->fresh()->reason)->toBeNull()
        ->and($enrichment->fresh()->attempts)->toBe(0)
        ->and($enrichment->fresh()->removed_at)->toBeNull()
        ->and($enrichment->fresh()->removed_by)->toBeNull()
        ->and($enrichment->fresh()->written_at)->toBeNull();

    Queue::assertPushedOn('enrichment', EnrichEntity::class, fn (EnrichEntity $job) => $job->enrichmentId === $enrichment->id);
    Queue::assertPushed(EnrichEntity::class, 1);
})->with([EnrichmentStatus::Removed, EnrichmentStatus::Failed, EnrichmentStatus::NotFound, EnrichmentStatus::Skipped]);

it('refuses to queue a done, running or queued enrichment again', function (EnrichmentStatus $status) {
    Queue::fake();
    $enrichment = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'rw-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234', 'status' => $status]);

    try {
        app(EnrichmentRemoval::class)->reenrich($this->realmAdmin, $enrichment);
        $this->fail('Enriching again was not refused.');
    } catch (EnrichmentChangeRefused) {
        expect($enrichment->fresh()->status)->toBe($status);
        Queue::assertNothingPushed();
    }
})->with([EnrichmentStatus::Done, EnrichmentStatus::Running, EnrichmentStatus::Queued]);

it('refuses a contributor who asks to enrich again', function () {
    Queue::fake();
    $contributor = User::factory()->create();
    app(MembershipManager::class)->add($contributor, $this->realm, RealmRole::Contributor);
    $enrichment = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'rw-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234', 'status' => EnrichmentStatus::Failed]);

    try {
        app(EnrichmentRemoval::class)->reenrich($contributor, $enrichment);
        $this->fail('Enriching again was not refused.');
    } catch (AuthorizationException) {
        expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Failed);
        Queue::assertNothingPushed();
    }
});

it('asks the source again for a removed enrichment that is enriched again instead of replaying its old result', function () {
    Queue::fake();
    removalWork($this->realm, 'rw-1', 'Mezzanine', '1234');
    $enrichment = removalEnrich($this->realm, 'rw-1', '1234');
    app(EnrichmentRemoval::class)->remove($this->realmAdmin, $enrichment);
    Cache::flush();

    app(EnrichmentRemoval::class)->reenrich($this->realmAdmin, $enrichment);
    (new EnrichEntity($enrichment->id))->handle(app(Enricher::class));

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and(removalEdgeCount($enrichment))->toBe(4);

    Http::assertSentCount(2);
});
