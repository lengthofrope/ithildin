<?php

use App\Graph\Neo4jConnection;
use App\Imports\ImportBatches;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportDecision;
use App\Imports\ImportProposer;
use App\Imports\ImportReview;
use App\Imports\ImportRowStatus;
use App\Imports\ProposeImportBatch;
use App\Imports\WriteImportBatch;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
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
 * The record mapping: artist made work, work part of a fixed collection, artists checked by hand.
 *
 * @return array<string, mixed>
 */
function writeJobMapping(): array
{
    return [
        'columns' => ['artist_id' => 'Artist.external_ids.discogs', 'Artist' => 'Artist.name', 'Title' => 'Work.title', 'release_id' => 'Work.external_ids.discogs'],
        'edges' => [['type' => 'MADE', 'from' => 'Artist', 'to' => 'Work']],
        'constants' => [['type' => 'PART_OF', 'from' => 'Work', 'to' => ['label' => 'Collection', 'name' => 'Vinyl collection']]],
        'check_labels' => ['Artist'],
    ];
}

/**
 * Upload the CSV contents into the realm and propose it through the queued job, leaving the batch in review.
 */
function writeJobBatch(string $csv, Realm $realm, User $user, string $visibility = 'shared'): ImportBatch
{
    $path = tempnam(sys_get_temp_dir(), 'write');
    file_put_contents($path, $csv);
    $batch = app(ImportBatches::class)->upload($user, $realm, new UploadedFile($path, 'export.csv', null, null, true), NoteVisibility::from($visibility));

    ProposeImportBatch::dispatch($batch->id, writeJobMapping());

    return $batch->fresh();
}

/**
 * Run a Cypher query on the test graph and return its rows as arrays.
 *
 * @param array<string, mixed> $parameters
 * @return list<array<string, mixed>>
 */
function writeJobRows(string $cypher, array $parameters = []): array
{
    $rows = [];

    foreach (test()->graph()->run($cypher, $parameters) as $row) {
        $rows[] = $row->toArray();
    }

    return $rows;
}

/**
 * The MADE edges of the graph as "artist id -> work title", sorted.
 *
 * @return list<string>
 */
function writeJobMade(): array
{
    return array_map(fn (array $row) => $row['artist'].' -> '.$row['title'], writeJobRows('MATCH (a:Artist)-[:MADE]->(w:Work) RETURN a.id AS artist, w.title AS title ORDER BY artist, title'));
}

it('is a queued job', function () {
    expect(new WriteImportBatch(1))->toBeInstanceOf(ShouldQueue::class);
});

it('writes every proposed row with its import row and batch, marks the rows written and the batch done', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n501,Nova,Night Signals,100007\n502,Delta Moth,,100004\n503,Cobalt Sky,Album 3,100003\n", $this->realm, $this->admin);

    app(ImportReview::class)->approve($this->admin, $batch);

    $rows = $batch->rows()->orderBy('row_number')->get();
    $edges = writeJobRows('MATCH ()-[r:MADE|PART_OF]->() RETURN r.import_row_id AS row, r.import_batch_id AS batch, r.realm_id AS realm, r.author_id AS author, r.visibility AS visibility, r.origin AS origin, r.status AS status, r.confidence AS confidence ORDER BY row');

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Done)
        ->and($batch->fresh()->processed_rows)->toBe(4)
        ->and($rows->pluck('status')->all())->toBe([ImportRowStatus::Written, ImportRowStatus::Duplicate, ImportRowStatus::Skipped, ImportRowStatus::Written])
        ->and(array_column($edges, 'row'))->toBe([$rows[0]->id, $rows[0]->id, $rows[3]->id, $rows[3]->id])
        ->and(array_unique(array_column($edges, 'batch')))->toBe([$batch->id])
        ->and($edges[0])->toMatchArray(['realm' => $this->realm->id, 'author' => $this->admin->id, 'visibility' => 'shared', 'origin' => 'user', 'status' => 'approved', 'confidence' => 1.0])
        ->and(writeJobRows('MATCH (n) RETURN labels(n)[0] AS label, n.created_by_batch AS batch ORDER BY label'))->toBe([
            ['label' => 'Artist', 'batch' => $batch->id],
            ['label' => 'Artist', 'batch' => $batch->id],
            ['label' => 'Collection', 'batch' => $batch->id],
            ['label' => 'Work', 'batch' => $batch->id],
            ['label' => 'Work', 'batch' => $batch->id],
        ]);
});

it('carries the batch visibility onto the edges', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n", $this->realm, $this->admin, 'private');

    app(ImportReview::class)->approve($this->admin, $batch);

    expect(array_unique(array_column(writeJobRows('MATCH ()-[r]->() RETURN r.visibility AS visibility'), 'visibility')))->toBe(['private']);
});

it('links a conflict to the picked graph candidate without creating a node or touching its properties', function () {
    $this->graph()->run("CREATE (:Artist {id: 'nova-1', realm_id: \$realmId, name: 'Nova'}), (:Artist {id: 'nova-2', realm_id: \$realmId, name: 'Nova', aliases: ['NOVA']})", ['realmId' => $this->realm->id]);
    $this->mentionBareNodes();
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n,nova,Night Signals,100007\n", $this->realm, $this->admin);
    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::pick('nova-2'));

    app(ImportReview::class)->approve($this->admin, $batch);

    expect(writeJobMade())->toBe(['nova-2 -> Night Signals'])
        ->and(writeJobRows('MATCH (a:Artist) RETURN a.id AS id, a.name AS name, a.created_by_batch AS batch ORDER BY id'))->toBe([
            ['id' => 'nova-1', 'name' => 'Nova', 'batch' => null],
            ['id' => 'nova-2', 'name' => 'Nova', 'batch' => null],
        ]);
});

it('leaves a picked graph node edited after the proposal as it is', function () {
    $this->graph()->run("CREATE (:Artist {id: 'nova-1', realm_id: \$realmId, name: 'Nova'}), (:Artist {id: 'nova-2', realm_id: \$realmId, name: 'Nova', aliases: ['NOVA']})", ['realmId' => $this->realm->id]);
    $this->mentionBareNodes();
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n,nova,Night Signals,100007\n", $this->realm, $this->admin);
    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::pick('nova-2'));
    $this->graph()->run("MATCH (a:Artist {id: 'nova-2'}) SET a.name = 'Nova Prime', a.aliases = []");

    app(ImportReview::class)->approve($this->admin, $batch);

    expect(writeJobRows("MATCH (a:Artist {id: 'nova-2'}) RETURN a.name AS name, size(a.aliases) AS aliases, a.created_by_batch AS batch"))->toBe([['name' => 'Nova Prime', 'aliases' => 0, 'batch' => null]]);
});

it('creates a conflict as its own node on keep both', function () {
    $this->graph()->run("CREATE (:Artist {id: 'nova-1', realm_id: \$realmId, name: 'Nova'}), (:Artist {id: 'nova-2', realm_id: \$realmId, name: 'Nova'})", ['realmId' => $this->realm->id]);
    $this->mentionBareNodes();
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n,Nova,Night Signals,100007\n", $this->realm, $this->admin);
    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::keepBoth());

    app(ImportReview::class)->approve($this->admin, $batch);

    $derived = ImportProposer::nodeId($this->realm->id, 'Artist', 'name:nova');

    expect(writeJobMade())->toBe([$derived.' -> Night Signals'])
        ->and(writeJobRows('MATCH (a:Artist {id: $id}) RETURN a.name AS name, a.created_by_batch AS batch', ['id' => $derived]))->toBe([['name' => 'Nova', 'batch' => $batch->id]]);
});

it('links an in-batch conflict to the picked in-batch entity', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n,Nova,Daybreak Tapes,100023\n502,Nova,Night Signals,100007\n501,Nova,Lunar Static,100031\n", $this->realm, $this->admin);
    $picked = ImportProposer::nodeId($this->realm->id, 'Artist', 'discogs:501');
    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::pick($picked));

    app(ImportReview::class)->approve($this->admin, $batch);

    $other = ImportProposer::nodeId($this->realm->id, 'Artist', 'discogs:502');

    expect(writeJobMade())->toEqualCanonicalizing([$picked.' -> Daybreak Tapes', $picked.' -> Lunar Static', $other.' -> Night Signals'])
        ->and(writeJobRows('MATCH (a:Artist {id: $id}) RETURN a.name AS name, reduce(s = "", i IN a.external_ids | s + i) AS ids', ['id' => $picked]))->toBe([['name' => 'Nova', 'ids' => 'discogs:501']])
        ->and(writeJobRows('MATCH (a:Artist) RETURN count(a) AS c'))->toBe([['c' => 2]]);
});

it('leaves a rejected new entity and its edges out while the rest of the row is written', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n,Nova,Night Signals,100007\n,Delta Moth,Album 4,100004\n", $this->realm, $this->admin);
    app(ImportReview::class)->decide($this->admin, $batch, 'Artist|name:nova', ImportDecision::reject());

    app(ImportReview::class)->approve($this->admin, $batch);

    expect(writeJobRows('MATCH (a:Artist) RETURN a.name AS name'))->toBe([['name' => 'Delta Moth']])
        ->and(writeJobRows('MATCH (w:Work)-[:PART_OF]->(:Collection) RETURN w.title AS title ORDER BY title'))->toBe([['title' => 'Album 4'], ['title' => 'Night Signals']])
        ->and($batch->fresh()->status)->toBe(ImportBatchStatus::Done);
});

it('writes nothing and marks the batch failed when a row cannot be written, and writes it once approved again', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n503,Cobalt Sky,Album 3,100003\n", $this->realm, $this->admin);
    $blocker = ImportProposer::nodeId($this->realm->id, 'Work', 'discogs:100003');
    $this->graph()->run('CREATE (:Work {id: $id, realm_id: 999, title: "Elsewhere"})', ['id' => $blocker]);

    expect(fn () => app(ImportReview::class)->approve($this->admin, $batch))->toThrow(Exception::class);

    $batch->refresh();

    expect($batch->status)->toBe(ImportBatchStatus::Failed)
        ->and($batch->error)->toContain($blocker)
        ->and($batch->rows()->pluck('status')->unique()->all())->toBe([ImportRowStatus::Proposed])
        ->and(writeJobRows('MATCH (n) RETURN count(n) AS c'))->toBe([['c' => 1]]);

    $this->graph()->run('MATCH (n {id: $id}) DELETE n', ['id' => $blocker]);
    app(ImportReview::class)->approve($this->admin, $batch);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Done)
        ->and($batch->fresh()->error)->toBeNull()
        ->and(writeJobMade())->toHaveCount(2);
});

it('takes the batch out of the graph when PostgreSQL fails after the graph write committed, and writes every edge once when approved again', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n503,Cobalt Sky,Album 3,100003\n", $this->realm, $this->admin);
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION refuse_done_batch() RETURNS trigger AS $$
        BEGIN
            RAISE EXCEPTION 'PostgreSQL refused to finish the batch';
        END;
        $$ LANGUAGE plpgsql;
        CREATE TRIGGER refuse_done_batch BEFORE UPDATE ON import_batches FOR EACH ROW WHEN (NEW.status = 'done') EXECUTE FUNCTION refuse_done_batch();
        SQL);

    expect(fn () => app(ImportReview::class)->approve($this->admin, $batch))->toThrow(Exception::class);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Failed)
        ->and($batch->fresh()->error)->toContain('PostgreSQL refused to finish the batch')
        ->and(writeJobRows('MATCH ()-[r]->() RETURN count(r) AS c'))->toBe([['c' => 0]])
        ->and(writeJobRows('MATCH (n) RETURN count(n) AS c'))->toBe([['c' => 0]]);

    DB::unprepared('DROP TRIGGER refuse_done_batch ON import_batches');
    app(ImportReview::class)->approve($this->admin, $batch->refresh());

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Done)
        ->and(writeJobMade())->toHaveCount(2)
        ->and(writeJobRows('MATCH ()-[r:PART_OF]->() RETURN count(r) AS c'))->toBe([['c' => 2]]);
});

it('still marks the batch failed and reports the error when taking it out of the graph fails', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n", $this->realm, $this->admin);
    $batch->update(['status' => ImportBatchStatus::Writing]);
    Exceptions::fake();
    $this->app->instance(Neo4jConnection::class, new Neo4jConnection('bolt://127.0.0.1:1', 'neo4j', 'unreachable', 1.0));

    (new WriteImportBatch($batch->id))->failed(new RuntimeException('The write broke.'));

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Failed)
        ->and($batch->fresh()->error)->toBe('The write broke.');
    Exceptions::assertReportedCount(1);
});

it('removes what an earlier attempt left in the graph before writing, so a re-approval writes every edge once', function () {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n503,Cobalt Sky,Album 3,100003\n", $this->realm, $this->admin);
    app(ImportReview::class)->approve($this->admin, $batch);
    $batch->rows()->where('status', ImportRowStatus::Written->value)->update(['status' => ImportRowStatus::Proposed->value]);
    $batch->refresh()->update(['status' => ImportBatchStatus::Failed, 'error' => 'The cleanup could not reach Neo4j.']);

    app(ImportReview::class)->approve($this->admin, $batch);

    expect($batch->fresh()->status)->toBe(ImportBatchStatus::Done)
        ->and(writeJobMade())->toHaveCount(2)
        ->and(writeJobRows('MATCH ()-[r:PART_OF]->() RETURN count(r) AS c'))->toBe([['c' => 2]]);
});

it('leaves a batch alone that is not being written', function (ImportBatchStatus $status) {
    $batch = writeJobBatch("artist_id,Artist,Title,release_id\n501,Nova,Night Signals,100007\n", $this->realm, $this->admin);
    $batch->update(['status' => $status]);

    WriteImportBatch::dispatch($batch->id);

    expect($batch->fresh()->status)->toBe($status)
        ->and(writeJobRows('MATCH (n) RETURN count(n) AS c'))->toBe([['c' => 0]]);
})->with([ImportBatchStatus::Review, ImportBatchStatus::Done, ImportBatchStatus::Undone]);
