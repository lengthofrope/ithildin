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
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Event::fake([EntitiesWritten::class]);
    Queue::fake([EnrichEntity::class]);
    Http::preventStrayRequests();

    $this->admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->admin);
    $settings->setKey($this->admin, EnrichmentSource::Discogs, 'discogs-secret-5555');
    $settings->enableSource($this->admin, EnrichmentSource::Discogs);

    $this->realm = Realm::factory()->create();
    $this->other = Realm::factory()->create();

    foreach ([$this->realm, $this->other] as $realm) {
        app(GraphWriter::class)->write(new GraphWrite(
            realmId: $realm->id,
            provenance: new Provenance(authorId: $this->admin->id, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
            nodes: [
                new NodeWrite('Person', "cp-{$realm->id}", ['name' => 'Bas']),
                new NodeWrite('Work', "cw-1-{$realm->id}", ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']]),
                new NodeWrite('Work', "cw-2-{$realm->id}", ['title' => 'Blue Lines', 'external_ids' => ['discogs:5678']]),
                new NodeWrite('Work', "cw-3-{$realm->id}", ['title' => 'Untitled']),
            ],
            edges: [
                new EdgeWrite('OWNS', "cp-{$realm->id}", "cw-1-{$realm->id}"),
                new EdgeWrite('OWNS', "cp-{$realm->id}", "cw-2-{$realm->id}"),
                new EdgeWrite('OWNS', "cp-{$realm->id}", "cw-3-{$realm->id}"),
            ],
        ));
    }
});

it('queues every eligible entity of the realm once', function () {
    $this->artisan('ithildin:enrich', ['realm' => $this->realm->id])
        ->expectsOutputToContain('2 queued')
        ->assertSuccessful();

    expect(Enrichment::query()->orderBy('node_id')->pluck('node_id')->all())->toBe(["cw-1-{$this->realm->id}", "cw-2-{$this->realm->id}"]);
    Queue::assertPushedTimes(EnrichEntity::class, 2);

    $this->artisan('ithildin:enrich', ['realm' => $this->realm->id])
        ->expectsOutputToContain('0 queued')
        ->assertSuccessful();

    Queue::assertPushedTimes(EnrichEntity::class, 2);
});

it('re-queues the failed and skipped rows of the realm with --retry and leaves the rest', function () {
    $this->artisan('ithildin:enrich', ['realm' => $this->realm->id])->assertSuccessful();
    $first = Enrichment::query()->where('node_id', "cw-1-{$this->realm->id}")->sole();
    $second = Enrichment::query()->where('node_id', "cw-2-{$this->realm->id}")->sole();
    $first->update(['status' => EnrichmentStatus::Failed, 'reason' => 'Discogs answered 503.', 'attempts' => 4]);
    $second->update(['status' => EnrichmentStatus::Skipped, 'reason' => 'inactive', 'attempts' => 1]);
    $done = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'cw-x', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1', 'status' => EnrichmentStatus::Done]);
    $notFound = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'cw-y', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '2', 'status' => EnrichmentStatus::NotFound]);
    $elsewhere = Enrichment::create(['realm_id' => $this->other->id, 'node_id' => 'cw-z', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '3', 'status' => EnrichmentStatus::Failed]);
    Queue::fake([EnrichEntity::class]);

    $this->artisan('ithildin:enrich', ['realm' => $this->realm->id, '--retry' => true])
        ->expectsOutputToContain('2 re-queued')
        ->assertSuccessful();

    expect($first->fresh()->status)->toBe(EnrichmentStatus::Queued)
        ->and($first->fresh()->attempts)->toBe(0)
        ->and($first->fresh()->reason)->toBeNull()
        ->and($second->fresh()->status)->toBe(EnrichmentStatus::Queued)
        ->and($done->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and($notFound->fresh()->status)->toBe(EnrichmentStatus::NotFound)
        ->and($elsewhere->fresh()->status)->toBe(EnrichmentStatus::Failed);
    Queue::assertPushedTimes(EnrichEntity::class, 2);
    Queue::assertPushed(EnrichEntity::class, fn (EnrichEntity $job) => $job->enrichmentId === $first->id);
    Queue::assertPushed(EnrichEntity::class, fn (EnrichEntity $job) => $job->enrichmentId === $second->id);
});

it('queues nothing and fails while enrichment is switched off', function () {
    app(EnrichmentSettings::class)->disable($this->admin);

    $this->artisan('ithildin:enrich', ['realm' => $this->realm->id])
        ->expectsOutputToContain('switched off')
        ->assertFailed();

    expect(Enrichment::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('fails for a realm that does not exist', function () {
    $this->artisan('ithildin:enrich', ['realm' => 999999])
        ->expectsOutputToContain('does not exist')
        ->assertFailed();

    Queue::assertNothingPushed();
});
