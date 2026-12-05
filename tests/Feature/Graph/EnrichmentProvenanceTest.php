<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use Tests\Support\RefreshesGraph;

uses(RefreshesGraph::class);

/**
 * An enrichment provenance for enrichment 21 from Discogs about release 249504 of work w-1, valid from 2026-12-02.
 */
function enrichmentProvenance(int $enrichmentId = 21): Provenance
{
    return new Provenance(
        authorId: 5,
        visibility: NoteVisibility::Shared,
        origin: 'enrichment',
        validFrom: CarbonImmutable::parse('2026-12-02T00:00:00Z'),
        enrichmentId: $enrichmentId,
        enrichmentSource: 'discogs',
        externalId: '249504',
        enrichedNodeId: 'w-1',
    );
}

it('accepts an enrichment as the one source reference', function () {
    $provenance = enrichmentProvenance();

    expect($provenance->sourceKind())->toBe('enrichment')
        ->and($provenance->sourceId())->toBe('21')
        ->and($provenance->isNoteSourced())->toBeFalse()
        ->and($provenance->isEnrichment())->toBeTrue();
});

it('refuses an enrichment next to another source reference', function () {
    new Provenance(
        authorId: 5,
        visibility: NoteVisibility::Shared,
        sourceNoteId: 'note-1',
        origin: 'enrichment',
        enrichmentId: 21,
        enrichmentSource: 'discogs',
        externalId: '249504',
        enrichedNodeId: 'w-1',
    );
})->throws(GraphWriteRefused::class);

it('refuses origin enrichment without an enrichment source', function () {
    new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: 'note-1', origin: 'enrichment');
})->throws(GraphWriteRefused::class);

it('refuses an enrichment source with origin user', function () {
    new Provenance(
        authorId: 5,
        visibility: NoteVisibility::Shared,
        enrichmentId: 21,
        enrichmentSource: 'discogs',
        externalId: '249504',
        enrichedNodeId: 'w-1',
    );
})->throws(GraphWriteRefused::class);

it('refuses an enrichment without its source, external id or enriched node', function (array $missing) {
    new Provenance(...[
        'authorId' => 5,
        'visibility' => NoteVisibility::Shared,
        'origin' => 'enrichment',
        'enrichmentId' => 21,
        'enrichmentSource' => 'discogs',
        'externalId' => '249504',
        'enrichedNodeId' => 'w-1',
        ...$missing,
    ]);
})->with([
    'source' => [['enrichmentSource' => null]],
    'external id' => [['externalId' => null]],
    'enriched node' => [['enrichedNodeId' => null]],
])->throws(GraphWriteRefused::class);

it('refuses enrichment details on a write that is no enrichment', function () {
    new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: 'note-1', enrichmentSource: 'discogs');
})->throws(GraphWriteRefused::class);

it('adds the enrichment references to the edge properties', function () {
    expect(enrichmentProvenance()->edgeProperties())->toMatchArray([
        'enrichment_id' => 21,
        'enrichment_source' => 'discogs',
        'external_id' => '249504',
        'enriched_node_id' => 'w-1',
        'origin' => 'enrichment',
    ])->not->toHaveKey('source_note_id');
});

/**
 * Write work w-1 into realm 7 from import row 11 of batch 3, so enrichment has an entity to enrich.
 */
function seedEnrichedWork(array $properties = ['title' => 'Dummy', 'external_ids' => ['discogs:249504']]): void
{
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: 7,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 11, importBatchId: 3),
        nodes: [new NodeWrite('Person', 'p-1', ['name' => 'Bas']), new NodeWrite('Work', 'w-1', $properties)],
        edges: [new EdgeWrite('OWNS', 'p-1', 'w-1')],
    ));
}

/**
 * The enrichment write of enrichment 21: Genre g-1 (create-only) with HAS_GENRE from w-1, plus any extra nodes.
 *
 * @param list<NodeWrite> $nodes
 * @param list<EdgeWrite> $edges
 */
function enrichmentWrite(array $nodes = [], array $edges = [], array $skipWhenMissing = []): GraphWrite
{
    return new GraphWrite(
        realmId: 7,
        provenance: enrichmentProvenance(),
        nodes: [new NodeWrite('Genre', 'g-1', ['name' => 'Trip Hop'], createOnly: true), ...$nodes],
        edges: [new EdgeWrite('HAS_GENRE', 'w-1', 'g-1'), ...$edges],
        skipWhenMissing: $skipWhenMissing,
    );
}

it('writes an enrichment edge with its provenance and an ADR-018 id', function () {
    seedEnrichedWork();

    app(GraphWriter::class)->write(enrichmentWrite());
    app(GraphWriter::class)->write(enrichmentWrite());

    $edges = $this->graph()->run('MATCH (:Work {id: "w-1"})-[r:HAS_GENRE]->(:Genre {id: "g-1"}) RETURN properties(r) AS r');
    $edge = $edges->first()->get('r')->toArray();

    expect($edges)->toHaveCount(1)
        ->and($edge)->toMatchArray([
            'origin' => 'enrichment',
            'enrichment_id' => 21,
            'enrichment_source' => 'discogs',
            'external_id' => '249504',
            'enriched_node_id' => 'w-1',
            'realm_id' => 7,
            'id' => EdgeWrite::idOf(7, 'enrichment', '21', 'HAS_GENRE', 'w-1', 'g-1'),
        ])
        ->and($edge)->toHaveKey('valid_from')
        ->and($edge)->not->toHaveKey('source_note_id');
});

it('marks the nodes an enrichment creates and leaves existing nodes untouched', function () {
    seedEnrichedWork();
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: 7,
        provenance: new Provenance(authorId: 5, visibility: NoteVisibility::Shared, importRowId: 12, importBatchId: 3),
        nodes: [new NodeWrite('Artist', 'a-1', ['name' => 'Massive Attack', 'aliases' => ['MA']])],
        edges: [new EdgeWrite('LIKES', 'p-1', 'a-1')],
    ));

    app(GraphWriter::class)->write(enrichmentWrite(
        nodes: [new NodeWrite('Artist', 'a-1', ['name' => 'Massive Attack (2)'], createOnly: true)],
        edges: [new EdgeWrite('MADE', 'a-1', 'w-1')],
    ));

    $nodes = $this->graph()->run('MATCH (n) WHERE n.id IN ["g-1", "a-1", "w-1"] RETURN n.id AS id, properties(n) AS p');
    $properties = [];

    foreach ($nodes as $row) {
        $properties[$row->get('id')] = $row->get('p')->toArray();
    }

    expect($properties['g-1']['created_by_enrichment'])->toBe(21)
        ->and($properties['a-1'])->not->toHaveKey('created_by_enrichment')
        ->and($properties['a-1']['name'])->toBe('Massive Attack')
        ->and($properties['w-1'])->not->toHaveKey('created_by_enrichment')
        ->and($properties['w-1']['created_by_batch'])->toBe(3);
});

it('refuses an enrichment write with a Person node', function () {
    seedEnrichedWork();

    expect(fn () => app(GraphWriter::class)->write(enrichmentWrite(
        nodes: [new NodeWrite('Person', 'p-9', ['name' => 'Someone'], createOnly: true)],
        edges: [new EdgeWrite('MADE', 'p-9', 'w-1')],
    )))->toThrow(GraphWriteRefused::class);

    expect($this->graph()->run('MATCH (n {id: "g-1"}) RETURN n'))->toHaveCount(0)
        ->and($this->graph()->run('MATCH (n {id: "p-9"}) RETURN n'))->toHaveCount(0);
});

it('refuses an enrichment edge to an existing Person', function () {
    seedEnrichedWork();

    expect(fn () => app(GraphWriter::class)->write(enrichmentWrite(edges: [new EdgeWrite('MADE', 'p-1', 'w-1')])))
        ->toThrow(GraphWriteRefused::class);

    expect($this->graph()->run('MATCH (n {id: "g-1"}) RETURN n'))->toHaveCount(0);
});

it('skips a write whose skip-when-missing node is not in the graph', function () {
    app(GraphWriter::class)->write(enrichmentWrite(skipWhenMissing: ['w-1']));

    expect($this->graph()->run('MATCH (n) RETURN n'))->toHaveCount(0);
});

it('skips a write whose skip-when-missing node lives in another realm', function () {
    seedEnrichedWork();

    app(GraphWriter::class)->write(new GraphWrite(
        realmId: 8,
        provenance: enrichmentProvenance(),
        nodes: [new NodeWrite('Genre', 'g-8', ['name' => 'Trip Hop'], createOnly: true)],
        edges: [new EdgeWrite('HAS_GENRE', 'w-1', 'g-8')],
        skipWhenMissing: ['w-1'],
    ));

    expect($this->graph()->run('MATCH (n {id: "g-8"}) RETURN n'))->toHaveCount(0);
});

it('writes a skip-when-missing write normally when its nodes are there', function () {
    seedEnrichedWork();

    app(GraphWriter::class)->write(enrichmentWrite(skipWhenMissing: ['w-1']));

    expect($this->graph()->run('MATCH (:Work {id: "w-1"})-[r:HAS_GENRE]->(:Genre {id: "g-1"}) RETURN r'))->toHaveCount(1);
});

it('applies the other writes of writeAll when one is skipped', function () {
    seedEnrichedWork();

    app(GraphWriter::class)->writeAll([
        new GraphWrite(
            realmId: 7,
            provenance: enrichmentProvenance(22),
            nodes: [new NodeWrite('Genre', 'g-2', ['name' => 'Jazz'], createOnly: true)],
            edges: [new EdgeWrite('HAS_GENRE', 'w-gone', 'g-2')],
            skipWhenMissing: ['w-gone'],
        ),
        enrichmentWrite(skipWhenMissing: ['w-1']),
    ]);

    expect($this->graph()->run('MATCH (n {id: "g-2"}) RETURN n'))->toHaveCount(0)
        ->and($this->graph()->run('MATCH (:Work {id: "w-1"})-[r:HAS_GENRE]->(:Genre {id: "g-1"}) RETURN r'))->toHaveCount(1);
});

it('refuses blank enrichment details on a write that is no enrichment', function () {
    new Provenance(authorId: 5, visibility: NoteVisibility::Shared, sourceNoteId: 'note-1', enrichmentSource: '');
})->throws(GraphWriteRefused::class);

it('refuses an enrichment write with a node that would change an existing node', function () {
    seedEnrichedWork();

    expect(fn () => app(GraphWriter::class)->write(enrichmentWrite(
        nodes: [new NodeWrite('Work', 'w-1', ['title' => 'Overwritten'])],
    )))->toThrow(GraphWriteRefused::class);

    expect($this->graph()->run('MATCH (n:Work {id: "w-1"}) RETURN n.title AS title')->first()->get('title'))->toBe('Dummy');
});
