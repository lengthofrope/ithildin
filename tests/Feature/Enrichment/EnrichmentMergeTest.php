<?php

use App\Enrichment\Enricher;
use App\Enrichment\EnrichmentSettings;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use App\Graph\EdgeWrite;
use App\Graph\EntitiesWritten;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeMerge;
use App\Graph\NodeMergeChange;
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

const MERGE_MB_ARTIST = '10adbe5e-a2c0-4bf3-8249-2b4cbf6e6ca8';

beforeEach(function () {
    Event::fake([EntitiesWritten::class]);
    Http::preventStrayRequests();
    config([
        'ithildin.enrichment.contact' => 'contact@example.test',
        'ithildin.enrichment.rate.musicbrainz' => ['attempts' => 100, 'seconds' => 1],
    ]);

    $this->admin = User::factory()->globalAdmin()->create();
    $settings = app(EnrichmentSettings::class);
    $settings->enable($this->admin);
    $settings->enableSource($this->admin, EnrichmentSource::MusicBrainz);

    $this->realm = Realm::factory()->create();

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
        nodes: [
            new NodeWrite('Person', 'mp-1', ['name' => 'Bas']),
            new NodeWrite('Work', 'mw-1', ['title' => 'Mezzanine']),
            new NodeWrite('Artist', 'ma-user', ['name' => 'Massive Attack', 'external_ids' => ['musicbrainz:'.MERGE_MB_ARTIST]]),
        ],
        edges: [new EdgeWrite('OWNS', 'mp-1', 'mw-1'), new EdgeWrite('LIKES', 'mp-1', 'ma-user')],
    ));

    foreach ([41 => 'ma-enriched', 42 => 'ma-enriched-2'] as $enrichmentId => $artistId) {
        app(GraphWriter::class)->write(new GraphWrite(
            realmId: $this->realm->id,
            provenance: new Provenance(
                authorId: 5,
                visibility: NoteVisibility::Shared,
                origin: 'enrichment',
                enrichmentId: $enrichmentId,
                enrichmentSource: 'discogs',
                externalId: '1234',
                enrichedNodeId: 'mw-1',
            ),
            nodes: [new NodeWrite('Artist', $artistId, ['name' => 'Massive Attack', 'external_ids' => ["discogs:{$enrichmentId}"]], createOnly: true)],
            edges: [new EdgeWrite('MADE', $artistId, 'mw-1')],
        ));
    }
});

/**
 * Who created the node, as stored on it.
 */
function mergedCreatedBy(string $id): mixed
{
    return test()->graph()->run('MATCH (n {id: $id}) RETURN n.created_by_enrichment AS created', ['id' => $id])->first()->get('created');
}

it('clears created_by_enrichment on the survivor when a user-backed node is merged into it', function () {
    app(NodeMerge::class)->merge($this->admin, $this->realm, 'ma-enriched', 'ma-user');

    expect(mergedCreatedBy('ma-enriched'))->toBeNull();
});

it('keeps created_by_enrichment when the merged node was also created by enrichment', function () {
    app(GraphWriter::class)->writeAll([new NodeMergeChange($this->realm->id, 'ma-enriched', 'ma-enriched-2')], replay: true);

    expect(mergedCreatedBy('ma-enriched'))->toBe(41);
});

it('clears the mark through the replayed merge change too', function () {
    app(GraphWriter::class)->writeAll([new NodeMergeChange($this->realm->id, 'ma-enriched', 'ma-user')], replay: true);

    expect(mergedCreatedBy('ma-enriched'))->toBeNull();
});

it('enriches the survivor once it is user-backed', function () {
    Http::fake(['musicbrainz.org/ws/2/artist/*' => Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/enrichment/musicbrainz/artist.json')), true))]);
    app(NodeMerge::class)->merge($this->admin, $this->realm, 'ma-enriched', 'ma-user');
    $enrichment = Enrichment::create(['realm_id' => $this->realm->id, 'node_id' => 'ma-user', 'label' => 'Artist', 'source' => EnrichmentSource::MusicBrainz, 'external_id' => MERGE_MB_ARTIST]);

    app(Enricher::class)->enrich($enrichment);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Done)
        ->and(test()->graph()->run("MATCH (:Artist {id: 'ma-enriched'})-[:HAS_GENRE]->(g:Genre) RETURN g.name AS name ORDER BY name")->map(fn ($row) => $row->get('name'))->toArray())->toBe(['downtempo', 'trip hop']);
});
