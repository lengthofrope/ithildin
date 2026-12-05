<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeMergeChange;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\GraphAmendment;
use App\Models\NodeRedirect;
use App\Models\Realm;
use App\Notes\NoteVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
});

/**
 * Write works rw-1 and rw-2 owned by rp-1 into the realm from an import row.
 */
function seedTwoWorks(int $realmId): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $realmId,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
        nodes: [new NodeWrite('Person', 'rp-1', ['name' => 'Bas']), new NodeWrite('Work', 'rw-1', ['title' => 'One']), new NodeWrite('Work', 'rw-2', ['title' => 'Two'])],
        edges: [new EdgeWrite('OWNS', 'rp-1', 'rw-1'), new EdgeWrite('OWNS', 'rp-1', 'rw-2')],
    ));
}

/**
 * The enrichment write of enrichment 31 about $workId: Genre rg-1 with HAS_GENRE from it.
 */
function genreEnrichmentOf(int $realmId, string $workId): GraphWrite
{
    return new GraphWrite(
        realmId: $realmId,
        provenance: new Provenance(
            authorId: 5,
            visibility: NoteVisibility::Shared,
            origin: 'enrichment',
            enrichmentId: 31,
            enrichmentSource: 'discogs',
            externalId: '249504',
            enrichedNodeId: $workId,
        ),
        nodes: [new NodeWrite('Genre', 'rg-1', ['name' => 'Trip Hop'], createOnly: true)],
        edges: [new EdgeWrite('HAS_GENRE', $workId, 'rg-1')],
    );
}

it('points the enrichment edges of a merged node at the survivor', function () {
    seedTwoWorks($this->realm->id);
    app(GraphWriter::class)->write(genreEnrichmentOf($this->realm->id, 'rw-2'));

    app(GraphWriter::class)->writeAll([new NodeMergeChange($this->realm->id, 'rw-1', 'rw-2')]);

    expect($this->graph()->run('MATCH ()-[r:HAS_GENRE {enrichment_id: 31}]->(:Genre {id: "rg-1"}) RETURN r.enriched_node_id AS id')->first()->get('id'))->toBe('rw-1');
});

it('writes the survivor as the enriched node when the enrichment names a merged node', function () {
    seedTwoWorks($this->realm->id);
    $amendment = GraphAmendment::create([
        'realm_id' => $this->realm->id,
        'kind' => GraphAmendmentKind::Alias,
        'node_ids' => ['rw-1', 'rw-old'],
        'payload' => ['names' => []],
    ]);
    NodeRedirect::create(['realm_id' => $this->realm->id, 'from_id' => 'rw-old', 'to_id' => 'rw-1', 'amendment_id' => $amendment->id]);

    app(GraphWriter::class)->write(genreEnrichmentOf($this->realm->id, 'rw-old'));

    expect($this->graph()->run('MATCH ()-[r:HAS_GENRE {enrichment_id: 31}]->(:Genre {id: "rg-1"}) RETURN r.enriched_node_id AS id')->first()->get('id'))->toBe('rw-1');
});
