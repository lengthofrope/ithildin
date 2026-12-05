<?php

use App\Enrichment\Enricher;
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
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    Event::fake([EntitiesWritten::class]);
    Http::preventStrayRequests();
    Http::fake(['api.discogs.com/releases/1234' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/enrichment/discogs/release-mezzanine.json')), true))]);

    $admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($admin);
    $settings->setKey($admin, EnrichmentSource::Discogs, 'discogs-secret-2222');
    $settings->enableSource($admin, EnrichmentSource::Discogs);

    $this->realm = Realm::factory()->create();

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
        nodes: [new NodeWrite('Person', 'dp-1', ['name' => 'Bas']), new NodeWrite('Work', 'dw-1', ['title' => 'Mezzanine', 'external_ids' => ['discogs:1234']])],
        edges: [new EdgeWrite('OWNS', 'dp-1', 'dw-1')],
    ));

    $this->enrichment = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'dw-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '1234']);
    app(Enricher::class)->enrich($this->enrichment);
});

it('adds exactly one level of new nodes, each marked as created by the enrichment', function () {
    $new = test()->graph()->run(
        'MATCH (n) WHERE NOT n:Note AND NOT n.id IN ["dp-1", "dw-1"] OPTIONAL MATCH (n)-[r]-(m) RETURN n.id AS id, n.created_by_enrichment AS created, collect(DISTINCT m.id) AS neighbours',
    );

    expect($new)->toHaveCount(4);

    foreach ($new as $node) {
        expect($node->get('created'))->toBe($this->enrichment->id)
            ->and($node->get('neighbours')->toArray())->toBe(['dw-1']);
    }

    expect(Enrichment::count())->toBe(1);
});

it('skips an enrichment of a node created by enrichment without asking the source', function () {
    $artistId = test()->graph()->run('MATCH (a:Artist) RETURN a.id AS id')->first()->get('id');
    $deeper = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => $artistId, 'label' => 'Artist', 'source' => EnrichmentSource::Discogs, 'external_id' => '4321']);

    app(Enricher::class)->enrich($deeper);

    expect($deeper->fresh()->status)->toBe(EnrichmentStatus::Skipped)
        ->and($deeper->fresh()->reason)->toBe('depth')
        ->and($deeper->fresh()->result)->toBeNull();

    Http::assertSentCount(1);
});
