<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\GraphWriteRefused;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Graph\UnknownOntologyType;
use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use Tests\Support\RefreshesGraph;

uses(RefreshesGraph::class);

const WRITER_NOTE_ID = '0193a6f0-0000-7000-8000-000000000001';

/**
 * A note-sourced provenance by author 5, shared, valid from 2026-12-01.
 */
function noteProvenance(NoteVisibility $visibility = NoteVisibility::Shared): Provenance
{
    return new Provenance(
        authorId: 5,
        visibility: $visibility,
        sourceNoteId: WRITER_NOTE_ID,
        validFrom: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
    );
}

/**
 * An import-sourced provenance for row 11 of batch 3.
 */
function importProvenance(int $rowId = 11, int $batchId = 3): Provenance
{
    return new Provenance(
        authorId: 5,
        visibility: NoteVisibility::Shared,
        importRowId: $rowId,
        importBatchId: $batchId,
        validFrom: CarbonImmutable::parse('2026-12-01T00:00:00Z'),
    );
}

/**
 * Count nodes and relationships in the test graph.
 *
 * @return array{nodes: int, edges: int}
 */
function graphCounts(): array
{
    $graph = test()->graph();

    return [
        'nodes' => $graph->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'),
        'edges' => $graph->run('MATCH ()-[r]->() RETURN count(r) AS c')->first()->get('c'),
    ];
}

it('merges nodes and creates edges with the full provenance', function () {
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: 7,
        provenance: importProvenance(),
        nodes: [
            new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
            new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis', 'aliases' => ['Miles']]),
        ],
        edges: [new EdgeWrite('LIKES', 'p-1', 'a-1')],
    ));

    $row = $this->graph()->run(
        'MATCH (p:Person {id: "p-1"})-[r:LIKES]->(a:Artist {id: "a-1"}) RETURN p, r, a',
    )->first();
    $person = $row->get('p');
    $artist = $row->get('a');
    $edge = $row->get('r')->getProperties()->toArray();

    expect($person->getProperty('realm_id'))->toBe(7)
        ->and($person->getProperty('name'))->toBe('Bas')
        ->and($artist->getProperty('aliases')->toArray())->toBe(['Miles'])
        ->and($edge['realm_id'])->toBe(7)
        ->and($edge['import_row_id'])->toBe(11)
        ->and($edge['import_batch_id'])->toBe(3)
        ->and($edge['author_id'])->toBe(5)
        ->and($edge['visibility'])->toBe('shared')
        ->and($edge['origin'])->toBe('user')
        ->and($edge['status'])->toBe('approved')
        ->and($edge['confidence'])->toBe(1.0)
        ->and($edge['valid_from']->toDateTime()->format('Y-m-d'))->toBe('2026-12-01')
        ->and($edge)->not->toHaveKey('source_note_id');
});

it('links a new node to an existing node of the same realm', function () {
    $writer = app(GraphWriter::class);
    $writer->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')]));

    $writer->write(new GraphWrite(7, importProvenance(12), [
        new NodeWrite('Genre', 'g-1', ['name' => 'Jazz']),
    ], [new EdgeWrite('HAS_GENRE', 'a-1', 'g-1')]));

    expect($this->graph()->run('MATCH (:Artist {id: "a-1"})-[r:HAS_GENRE]->(:Genre {id: "g-1"}) RETURN r.import_row_id AS row')->first()->get('row'))
        ->toBe(12);
});

it('refuses an unknown label, property or relationship type and stores nothing', function (GraphWrite $write, string $named) {
    expect(fn () => app(GraphWriter::class)->write($write))
        ->toThrow(UnknownOntologyType::class, $named);

    expect(graphCounts())->toBe(['nodes' => 0, 'edges' => 0]);
})->with([
    'label' => fn () => [new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Spaceship', 's-1', ['name' => 'Rocinante']),
    ], [new EdgeWrite('LIKES', 'p-1', 's-1')]), 'Spaceship'],
    'property' => fn () => [new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas', 'shoe_size' => 44]),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')]), 'shoe_size'],
    'relationship type' => fn () => [new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
    ], [new EdgeWrite('ADMIRES', 'p-1', 'a-1')]), 'ADMIRES'],
    'endpoints' => fn () => [new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
    ], [new EdgeWrite('PARENT_OF', 'p-1', 'a-1')]), 'PARENT_OF'],
]);

it('follows a replaced ontology', function () {
    config()->set('ontology', require base_path('tests/Fixtures/ontology.php'));
    $writer = app(GraphWriter::class);

    $writer->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Pet', 'pet-1', ['name' => 'Tijger', 'species' => 'cat']),
    ], [new EdgeWrite('OWNS', 'p-1', 'pet-1')]));

    expect(fn () => $writer->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')])))->toThrow(UnknownOntologyType::class, 'Artist');

    expect(graphCounts())->toBe(['nodes' => 2, 'edges' => 1]);
});

it('refuses a property value that is a map', function () {
    expect(fn () => app(GraphWriter::class)->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis', 'external_ids' => ['discogs' => '23755']]),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')])))->toThrow(GraphWriteRefused::class, 'external_ids');

    expect(graphCounts())->toBe(['nodes' => 0, 'edges' => 0]);
});

it('stores a synonym relationship type as its canonical type', function () {
    app(GraphWriter::class)->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
    ], [new EdgeWrite('enjoys', 'p-1', 'a-1')]));

    $types = $this->graph()->run('MATCH ()-[r]->() RETURN collect(type(r)) AS types')->first()->get('types')->toArray();

    expect($types)->toBe(['LIKES']);
});

it('cannot build a provenance without exactly one complete source reference', function (array $arguments) {
    expect(fn () => new Provenance(...['authorId' => 5, 'visibility' => NoteVisibility::Shared, ...$arguments]))
        ->toThrow(GraphWriteRefused::class);
})->with([
    'no source' => [[]],
    'both sources' => [['sourceNoteId' => WRITER_NOTE_ID, 'importRowId' => 11, 'importBatchId' => 3]],
    'row without batch' => [['importRowId' => 11]],
    'note with batch' => [['sourceNoteId' => WRITER_NOTE_ID, 'importBatchId' => 3]],
    'unknown origin' => [['sourceNoteId' => WRITER_NOTE_ID, 'origin' => 'gossip']],
    'confidence above 1' => [['sourceNoteId' => WRITER_NOTE_ID, 'confidence' => 1.5]],
]);

it('refuses an edge to an existing node of another realm and stores nothing', function () {
    $this->graph()->run('CREATE (:Artist {id: "a-other", realm_id: 8, name: "Miles Davis"})');

    expect(fn () => app(GraphWriter::class)->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-other')])))->toThrow(GraphWriteRefused::class, 'a-other');

    expect(graphCounts())->toBe(['nodes' => 1, 'edges' => 0]);
});

it('refuses to merge a node whose id belongs to another realm or label', function (string $existing) {
    $this->graph()->run($existing);

    expect(fn () => app(GraphWriter::class)->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Renamed']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')])))->toThrow(GraphWriteRefused::class, 'a-1');

    expect(graphCounts())->toBe(['nodes' => 1, 'edges' => 0])
        ->and($this->graph()->run('MATCH (n {id: "a-1"}) RETURN n.name AS name')->first()->get('name'))->toBe('Miles Davis');
})->with([
    'other realm' => 'CREATE (:Artist {id: "a-1", realm_id: 8, name: "Miles Davis"})',
    'other label' => 'CREATE (:Genre {id: "a-1", realm_id: 7, name: "Miles Davis"})',
]);

it('refuses a new node that no edge of the write connects and stores nothing', function () {
    expect(fn () => app(GraphWriter::class)->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
        new NodeWrite('Genre', 'g-lonely', ['name' => 'Jazz']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')])))->toThrow(GraphWriteRefused::class, 'g-lonely');

    expect(graphCounts())->toBe(['nodes' => 0, 'edges' => 0]);
});
