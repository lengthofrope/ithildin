<?php

use App\Enrichment\EnrichEntity;
use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Enrichment\QueueEnrichment;
use App\Graph\EdgeWrite;
use App\Graph\EntitiesWritten;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\ManualEntry;
use App\Graph\NodeMerge;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Imports\ImportBatches;
use App\Imports\ImportReview;
use App\Imports\ProposeImportBatch;
use App\Models\Enrichment;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    Queue::fake([EnrichEntity::class]);
    Storage::fake('local');

    $this->admin = User::factory()->globalAdmin()->create();
    $this->user = User::factory()->create();
    $this->realm = Realm::factory()->create();
    app(MembershipManager::class)->add($this->user, $this->realm, RealmRole::RealmAdmin);

    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->admin);
    $settings->setKey($this->admin, EnrichmentSource::Discogs, 'discogs-secret-3333');
    $settings->enableSource($this->admin, EnrichmentSource::Discogs);
    $settings->setKey($this->admin, EnrichmentSource::Tmdb, 'tmdb-secret-3333');
    $settings->enableSource($this->admin, EnrichmentSource::Tmdb);
    config(['ithildin.enrichment.contact' => 'enrichment@example.test']);
    $settings->enableSource($this->admin, EnrichmentSource::MusicBrainz);
});

/**
 * Write the nodes (and edges) into the test realm as an import row of the test user, each liked by person p-me.
 *
 * @param list<NodeWrite> $nodes
 * @param list<EdgeWrite> $edges
 */
function queueWrite(array $nodes, array $edges = [], int $rowId = 11): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: test()->realm->id,
        provenance: new Provenance(authorId: test()->user->id, visibility: NoteVisibility::Shared, importRowId: $rowId, importBatchId: 3),
        nodes: [new NodeWrite('Person', 'p-me', ['name' => 'Bas']), ...$nodes],
        edges: [...array_map(fn (NodeWrite $node) => new EdgeWrite('LIKES', 'p-me', $node->id), $nodes), ...$edges],
    ));
}

/**
 * The enrichment rows as "node source:external id status", sorted.
 *
 * @return list<string>
 */
function queuedRows(): array
{
    return Enrichment::query()->orderBy('node_id')->orderBy('source')->get()
        ->map(fn (Enrichment $row) => "{$row->node_id} {$row->source->value}:{$row->external_id} {$row->status->value}")
        ->all();
}

it('queues an approved extraction item of a work with a Discogs id', function () {
    $note = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->user->id, 'origin' => NoteOrigin::Capture, 'text' => 'I own Mezzanine']);
    $extraction = Extraction::create(['note_id' => $note->id, 'realm_id' => $this->realm->id, 'status' => ExtractionStatus::Proposed]);
    $item = $extraction->items()->create([
        'realm_id' => $this->realm->id,
        'status' => ExtractionItemStatus::Proposed,
        'kind' => 'node',
        'key' => 'mezz',
        'proposal' => ['label' => 'Work', 'properties' => ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']]],
    ]);

    app(ExtractionReview::class)->approve($this->user, $item);

    $nodeId = app(ExtractionReview::class)->nodeId($item->fresh());
    expect(queuedRows())->toBe(["{$nodeId} discogs:1234 queued"])
        ->and(Enrichment::sole()->requested_by)->toBeNull()
        ->and(Enrichment::sole()->label)->toBe('Work');
    Queue::assertPushedTimes(EnrichEntity::class, 1);
    Queue::assertPushedOn('enrichment', EnrichEntity::class, fn (EnrichEntity $job) => $job->enrichmentId === Enrichment::sole()->id);
});

it('queues every work of a written import batch with a Discogs id', function () {
    $path = tempnam(sys_get_temp_dir(), 'queue');
    file_put_contents($path, "artist_id,Artist,Title,release_id\n501,Massive Attack,Mezzanine,1234\n501,Massive Attack,Blue Lines,5678\n");
    $batch = app(ImportBatches::class)->upload($this->user, $this->realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::Shared);
    ProposeImportBatch::dispatch($batch->id, [
        'columns' => ['artist_id' => 'Artist.external_ids.discogs', 'Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
    ]);

    app(ImportReview::class)->approve($this->user, $batch->fresh());

    expect(Enrichment::query()->orderBy('external_id')->pluck('external_id')->all())->toBe(['1234', '5678'])
        ->and(Enrichment::query()->pluck('status')->unique()->all())->toBe([EnrichmentStatus::Queued]);
    Queue::assertPushedTimes(EnrichEntity::class, 2);
});

it('queues a work with a Discogs id that a manual entry links to', function () {
    $settings = app(EnrichmentSettings::class);
    $settings->disable($this->admin);
    queueWrite([new NodeWrite('Work', 'w-mezz', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']])]);
    $settings->enable($this->admin);

    app(ManualEntry::class)->addFact($this->user, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'OWNS', 'w-mezz');

    expect(queuedRows())->toBe(['w-mezz discogs:1234 queued']);
    Queue::assertPushedTimes(EnrichEntity::class, 1);
});

it('queues nothing for a work without external id, a genre, an artist only Discogs knows, or an id of an unknown source', function () {
    queueWrite([
        new NodeWrite('Work', 'w-plain', ['title' => 'Untitled']),
        new NodeWrite('Genre', 'g-1', ['name' => 'Trip-Hop']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Massive Attack', 'external_ids' => ['discogs:4321']]),
        new NodeWrite('Work', 'w-other', ['title' => 'Other', 'external_ids' => ['imdb:tt0137523']]),
    ], [new EdgeWrite('HAS_GENRE', 'w-plain', 'g-1')]);

    expect(queuedRows())->toBe([]);
    Queue::assertNothingPushed();
});

it('queues nothing for a node created by enrichment that a user write links to', function () {
    queueWrite([new NodeWrite('Work', 'w-mezz', ['title' => 'Mezzanine'])]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(
            authorId: $this->user->id,
            visibility: NoteVisibility::Shared,
            origin: 'enrichment',
            enrichmentId: 21,
            enrichmentSource: 'discogs',
            externalId: '1234',
            enrichedNodeId: 'w-mezz',
        ),
        nodes: [new NodeWrite('Artist', 'a-enriched', ['name' => 'Massive Attack', 'external_ids' => ['musicbrainz:10adbe5e-a2c0-4bf3-8249-2b4cbf6e6ca8']], createOnly: true)],
        edges: [new EdgeWrite('MADE', 'a-enriched', 'w-mezz')],
    ));

    queueWrite([], [new EdgeWrite('LIKES', 'p-me', 'a-enriched')], rowId: 12);

    expect(queuedRows())->toBe([]);
    Queue::assertNothingPushed();
});

it('queues only the new source when a later write adds an external id, and nothing when the same entity is written again', function () {
    queueWrite([new NodeWrite('Work', 'w-mezz', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']])]);
    queueWrite([new NodeWrite('Work', 'w-mezz', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234', 'tmdb:movie/550']])], rowId: 12);
    queueWrite([new NodeWrite('Work', 'w-mezz', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234', 'tmdb:movie/550']])], rowId: 13);

    expect(queuedRows())->toBe(['w-mezz discogs:1234 queued', 'w-mezz tmdb:movie/550 queued']);
    Queue::assertPushedTimes(EnrichEntity::class, 2);
});

it('queues the survivor of a node a later merge removed', function () {
    $settings = app(EnrichmentSettings::class);
    $settings->disable($this->admin);
    queueWrite([
        new NodeWrite('Work', 'w-old', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']]),
        new NodeWrite('Work', 'w-survivor', ['title' => 'Mezzanine', 'external_ids' => ['discogs:5678']]),
    ]);
    app(NodeMerge::class)->merge($this->admin, $this->realm, 'w-survivor', 'w-old');
    $settings->enable($this->admin);

    app(QueueEnrichment::class)->handle(new EntitiesWritten($this->realm->id, $this->user->id, ['w-old']));

    expect(Enrichment::query()->pluck('node_id')->unique()->values()->all())->toBe(['w-survivor'])
        ->and(Enrichment::query()->pluck('external_id')->all())->toContain('5678');
});

it('queues nothing while enrichment is switched off globally or for the source, and sends nothing', function (Closure $switchOff) {
    $switchOff(app(EnrichmentSettings::class), $this->admin);

    queueWrite([new NodeWrite('Work', 'w-mezz', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']])]);

    expect(queuedRows())->toBe([]);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
})->with([
    'globally' => [fn (EnrichmentSettings $settings, User $admin) => $settings->disable($admin)],
    'the source' => [fn (EnrichmentSettings $settings, User $admin) => $settings->disableSource($admin, EnrichmentSource::Discogs)],
    'the key removed' => [fn (EnrichmentSettings $settings, User $admin) => $settings->removeKey($admin, EnrichmentSource::Discogs)],
]);

it('queues the enrichment only once the surrounding database transaction has committed', function () {
    DB::transaction(function () {
        queueWrite([new NodeWrite('Work', 'w-mezz', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']])]);

        expect(queuedRows())->toBe([]);
    });

    expect(queuedRows())->toBe(['w-mezz discogs:1234 queued']);
});

it('leaves a failed row alone that was removed while the retry read it', function () {
    $row = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'w-mezz', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234', 'status' => EnrichmentStatus::Failed]);
    Enrichment::retrieved(fn (Enrichment $read) => Enrichment::query()->whereKey($read->id)->update(['status' => EnrichmentStatus::Removed]));

    $requeued = app(QueueEnrichment::class)->retry($this->realm->id);

    expect($requeued)->toBe([])
        ->and(Enrichment::query()->whereKey($row->id)->value('status'))->toBe(EnrichmentStatus::Removed);
    Queue::assertNothingPushed();
});
