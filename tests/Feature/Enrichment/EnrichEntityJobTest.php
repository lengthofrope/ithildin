<?php

use App\Enrichment\EnrichEntity;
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
use App\Models\EnrichmentCall;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Event::fake([EntitiesWritten::class]);
    Http::preventStrayRequests();

    $this->admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->admin);
    $settings->setKey($this->admin, EnrichmentSource::Discogs, 'discogs-secret-4444');
    $settings->enableSource($this->admin, EnrichmentSource::Discogs);

    $this->realm = Realm::factory()->create();
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $this->admin->id, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
        nodes: [new NodeWrite('Person', 'jp-1', ['name' => 'Bas']), new NodeWrite('Work', 'jw-1', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']])],
        edges: [new EdgeWrite('OWNS', 'jp-1', 'jw-1')],
    ));

    $this->row = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'jw-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234']);
});

/**
 * Run the job of the row once with fake queue interactions and return it, so releases can be asserted.
 */
function runEnrichJob(Enrichment $row): EnrichEntity
{
    $job = (new EnrichEntity($row->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

/**
 * The number of nodes in the test realm's graph.
 */
function enrichJobNodeCount(): int
{
    return test()->graph()->run('MATCH (n {realm_id: $realm}) RETURN count(n) AS n', ['realm' => test()->realm->id])->first()->get('n');
}

/**
 * The Mezzanine release fixture.
 *
 * @return array<string, mixed>
 */
function enrichJobRelease(): array
{
    return json_decode(file_get_contents(base_path('tests/Fixtures/enrichment/discogs/release-mezzanine.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('is a queued job on the enrichment queue', function () {
    $job = new EnrichEntity($this->row->id);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job->queue)->toBe('enrichment');
});

it('enriches the row and marks it done', function () {
    Http::fake(['api.discogs.com/releases/1234' => Http::response(enrichJobRelease())]);

    $job = runEnrichJob($this->row);

    $job->assertNotReleased();
    expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and($this->row->fresh()->attempts)->toBe(1)
        ->and(enrichJobNodeCount())->toBeGreaterThan(2);
});

it('skips the row and sends nothing when enrichment was switched off after queueing', function (Closure $switchOff) {
    Http::fake();
    $switchOff(app(EnrichmentSettings::class), $this->admin);

    runEnrichJob($this->row)->assertNotReleased();

    expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Skipped)
        ->and($this->row->fresh()->reason)->toBe('inactive');
    Http::assertNothingSent();
})->with([
    'globally' => [fn (EnrichmentSettings $settings, User $admin) => $settings->disable($admin)],
    'the source' => [fn (EnrichmentSettings $settings, User $admin) => $settings->disableSource($admin, EnrichmentSource::Discogs)],
    'the key removed' => [fn (EnrichmentSettings $settings, User $admin) => $settings->removeKey($admin, EnrichmentSource::Discogs)],
]);

it('retries a timeout with the backoff and fails after the last attempt, leaving the graph unchanged', function () {
    Http::fake(['api.discogs.com/*' => fn () => throw new ConnectionException('Operation timed out')]);
    $before = enrichJobNodeCount();

    foreach ([30, 120, 600] as $attempt => $delay) {
        runEnrichJob($this->row)->assertReleased(delay: $delay);
        expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Queued)
            ->and($this->row->fresh()->attempts)->toBe($attempt + 1);
    }

    runEnrichJob($this->row)->assertNotReleased();

    expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Failed)
        ->and($this->row->fresh()->reason)->toContain('could not be reached')
        ->and($this->row->fresh()->attempts)->toBe(4)
        ->and(enrichJobNodeCount())->toBe($before)
        ->and(EnrichmentCall::query()->count())->toBe(4);
});

it('retries a 429 after its Retry-After and fails after the last attempt', function () {
    Http::fake(['api.discogs.com/*' => Http::response('', 429, ['Retry-After' => '7'])]);

    foreach (range(1, 3) as $attempt) {
        runEnrichJob($this->row)->assertReleased(delay: 7);
    }

    runEnrichJob($this->row)->assertNotReleased();

    expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Failed)
        ->and($this->row->fresh()->reason)->toContain('429')
        ->and(EnrichmentCall::query()->count())->toBe(4);
});

it('retries a 429 without Retry-After with the backoff', function () {
    Http::fake(['api.discogs.com/*' => Http::response('', 429)]);

    runEnrichJob($this->row)->assertReleased(delay: 30);
});

it('ends without retry on an unknown id, a refused key or a malformed answer', function (Closure $response, EnrichmentStatus $status, string $reason) {
    Http::fake(['api.discogs.com/*' => $response()]);

    runEnrichJob($this->row)->assertNotReleased();

    expect($this->row->fresh()->status)->toBe($status)
        ->and($this->row->fresh()->reason)->toContain($reason)
        ->and($this->row->fresh()->attempts)->toBe(1)
        ->and(EnrichmentCall::query()->count())->toBe(1);
})->with([
    '404' => [fn () => Http::response(['message' => 'Release not found.'], 404), EnrichmentStatus::NotFound, 'does not know'],
    '401' => [fn () => Http::response(['message' => 'You must authenticate.'], 401), EnrichmentStatus::Failed, 'refused'],
    'malformed JSON' => [fn () => Http::response('<html>oops</html>', 200), EnrichmentStatus::Failed, 'JSON'],
]);

it('releases the job without a request or a counted attempt when the local budget is spent', function () {
    Http::fake();
    config(['ithildin.enrichment.rate.discogs' => ['attempts' => 1, 'seconds' => 60]]);
    RateLimiter::hit('enrichment-rate:discogs', 60);

    $job = runEnrichJob($this->row);

    $job->assertReleased();
    expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Queued)
        ->and($this->row->fresh()->attempts)->toBe(0)
        ->and($this->row->fresh()->reason)->toBeNull();
    Http::assertNothingSent();
});

it('exits without a request when another job already claimed the row or it is done', function (EnrichmentStatus $status) {
    Http::fake();
    $this->row->update(['status' => $status]);

    runEnrichJob($this->row)->assertNotReleased();

    expect($this->row->fresh()->status)->toBe($status)
        ->and($this->row->fresh()->attempts)->toBe(0);
    Http::assertNothingSent();
})->with([EnrichmentStatus::Running, EnrichmentStatus::Done, EnrichmentStatus::Removed]);

it('takes the running row over when the queue delivers the same job again after its worker died', function () {
    Http::fake(['api.discogs.com/releases/1234' => Http::response(enrichJobRelease())]);
    $this->row->update(['status' => EnrichmentStatus::Running]);
    $job = (new EnrichEntity($this->row->id))->withFakeQueueInteractions();
    $job->job->attempts = 2;

    app()->call([$job, 'handle']);

    expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Done);
    Http::assertSentCount(1);
});

it('lets only the first of two jobs for one row run', function () {
    Http::fake(['api.discogs.com/releases/1234' => Http::response(enrichJobRelease())]);

    runEnrichJob($this->row);
    runEnrichJob($this->row);

    Http::assertSentCount(1);
});

it('marks the row failed when the job fails for another reason', function () {
    $this->row->update(['status' => EnrichmentStatus::Running]);

    (new EnrichEntity($this->row->id))->failed(new RuntimeException('Neo4j went away'));

    expect($this->row->fresh()->status)->toBe(EnrichmentStatus::Failed)
        ->and($this->row->fresh()->reason)->toBe('Neo4j went away');
});
