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

it('links every node a note-sourced write touches to the note with the same provenance', function () {
    $this->graph()->run('CREATE (:Note {id: $id, realm_id: 7, author_id: 5, visibility: "private"})', ['id' => WRITER_NOTE_ID]);
    $this->graph()->run('CREATE (:Artist {id: "a-1", realm_id: 7, name: "Miles Davis"})');

    app(GraphWriter::class)->write(new GraphWrite(7, noteProvenance(NoteVisibility::Private), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')]));

    $mentions = $this->graph()->run(
        'MATCH (n)-[m:MENTIONED_IN]->(:Note {id: $id}) RETURN n.id AS id, m ORDER BY id',
        ['id' => WRITER_NOTE_ID],
    );

    expect($mentions->map(fn ($row) => $row->get('id'))->toArray())->toBe(['a-1', 'p-1']);

    $mention = $mentions->first()->get('m')->getProperties()->toArray();
    expect($mention['realm_id'])->toBe(7)
        ->and($mention['source_note_id'])->toBe(WRITER_NOTE_ID)
        ->and($mention['author_id'])->toBe(5)
        ->and($mention['visibility'])->toBe('private')
        ->and($mention['origin'])->toBe('user')
        ->and($mention['status'])->toBe('approved')
        ->and($mention['confidence'])->toBe(1.0)
        ->and($mention['valid_from']->toDateTime()->format('Y-m-d'))->toBe('2026-12-01')
        ->and($mention)->not->toHaveKey('import_row_id');

    expect($this->graph()->run('MATCH ()-[r:LIKES]->() RETURN r.source_note_id AS id')->first()->get('id'))->toBe(WRITER_NOTE_ID);
});

it('creates the note node in the realm when the note is not in the graph yet', function () {
    app(GraphWriter::class)->write(new GraphWrite(7, noteProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Person', 'p-2', ['name' => 'Anna']),
    ], [new EdgeWrite('PARENT_OF', 'p-1', 'p-2')]));

    $note = $this->graph()->run('MATCH (n:Note {id: $id}) RETURN n', ['id' => WRITER_NOTE_ID])->first()->get('n');

    expect($note->getProperty('realm_id'))->toBe(7)
        ->and($note->getProperty('author_id'))->toBe(5)
        ->and($note->getProperty('visibility'))->toBe('shared')
        ->and($this->graph()->run('MATCH ()-[m:MENTIONED_IN]->(:Note) RETURN count(m) AS c')->first()->get('c'))->toBe(2);
});

it('does not mention a node twice for the same note', function () {
    $writer = app(GraphWriter::class);
    $write = new GraphWrite(7, noteProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Person', 'p-2', ['name' => 'Anna']),
    ], [new EdgeWrite('PARENT_OF', 'p-1', 'p-2')]);

    $writer->write($write);
    $writer->write(new GraphWrite(7, noteProvenance(), [], [new EdgeWrite('SIBLING_OF', 'p-1', 'p-2')]));

    expect($this->graph()->run('MATCH ()-[m:MENTIONED_IN]->(:Note) RETURN count(m) AS c')->first()->get('c'))->toBe(2);
});

it('refuses a note-sourced write when the note node belongs to another realm', function () {
    $this->graph()->run('CREATE (:Note {id: $id, realm_id: 8})', ['id' => WRITER_NOTE_ID]);

    expect(fn () => app(GraphWriter::class)->write(new GraphWrite(7, noteProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Person', 'p-2', ['name' => 'Anna']),
    ], [new EdgeWrite('PARENT_OF', 'p-1', 'p-2')])))->toThrow(GraphWriteRefused::class, WRITER_NOTE_ID);

    expect(graphCounts())->toBe(['nodes' => 1, 'edges' => 0]);
});

it('marks the nodes an import write creates with its batch and leaves existing nodes alone', function () {
    $writer = app(GraphWriter::class);
    $writer->write(new GraphWrite(7, importProvenance(11, 3), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')]));

    $writer->write(new GraphWrite(7, importProvenance(21, 4), [
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis']),
        new NodeWrite('Work', 'w-1', ['title' => 'Kind of Blue']),
    ], [new EdgeWrite('MADE', 'a-1', 'w-1')]));

    $batches = $this->graph()->run('MATCH (n) RETURN n.id AS id, n.created_by_batch AS batch ORDER BY id')
        ->map(fn ($row) => [$row->get('id'), $row->get('batch')])->toArray();

    expect($batches)->toBe([['a-1', 3], ['p-1', 3], ['w-1', 4]]);
});

it('does not mark nodes a note-sourced write creates with a batch', function () {
    app(GraphWriter::class)->write(new GraphWrite(7, noteProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Person', 'p-2', ['name' => 'Anna']),
    ], [new EdgeWrite('PARENT_OF', 'p-1', 'p-2')]));

    expect($this->graph()->run('MATCH (n) WHERE n.created_by_batch IS NOT NULL RETURN count(n) AS c')->first()->get('c'))->toBe(0);
});

it('updates the properties of a node written again without duplicating it', function () {
    $writer = app(GraphWriter::class);
    $writer->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Davis', 'kind' => 'person']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')]));

    $writer->write(new GraphWrite(7, importProvenance(12), [
        new NodeWrite('Artist', 'a-1', ['name' => 'Miles Dewey Davis', 'aliases' => ['Miles Davis']]),
    ]));

    $artist = $this->graph()->run('MATCH (a:Artist) RETURN a')->first()->get('a');

    expect($this->graph()->run('MATCH (a:Artist) RETURN count(a) AS c')->first()->get('c'))->toBe(1)
        ->and($artist->getProperty('name'))->toBe('Miles Dewey Davis')
        ->and($artist->getProperty('aliases')->toArray())->toBe(['Miles Davis'])
        ->and($artist->getProperty('kind'))->toBe('person')
        ->and($artist->getProperty('realm_id'))->toBe(7);
});

it('writes a create-only node only when it is missing and never overwrites an existing node', function () {
    $writer = app(GraphWriter::class);
    $writer->write(new GraphWrite(7, importProvenance(11, 3), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Artist', 'a-1', ['name' => 'Edited by hand', 'kind' => 'person']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-1')]));

    $writer->write(new GraphWrite(7, importProvenance(21, 4), [
        new NodeWrite('Artist', 'a-1', ['name' => 'Snapshot'], createOnly: true),
        new NodeWrite('Artist', 'a-2', ['name' => 'Recreated'], createOnly: true),
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
    ], [new EdgeWrite('LIKES', 'p-1', 'a-2'), new EdgeWrite('LIKES', 'p-1', 'a-1')]));

    $rows = $this->graph()->run('MATCH (a:Artist) RETURN a.id AS id, a.name AS name, a.realm_id AS realm, a.created_by_batch AS batch ORDER BY id')
        ->map(fn ($row) => $row->toArray())->toArray();

    expect($rows)->toBe([
        ['id' => 'a-1', 'name' => 'Edited by hand', 'realm' => 7, 'batch' => 3],
        ['id' => 'a-2', 'name' => 'Recreated', 'realm' => 7, 'batch' => 4],
    ]);
});

it('refuses a note-sourced write whose visibility differs from the note node', function () {
    $this->graph()->run('CREATE (:Note {id: $id, realm_id: 7, author_id: 5, visibility: "private"})', ['id' => WRITER_NOTE_ID]);

    expect(fn () => app(GraphWriter::class)->write(new GraphWrite(7, noteProvenance(NoteVisibility::Shared), [
        new NodeWrite('Person', 'p-1', ['name' => 'Bas']),
        new NodeWrite('Person', 'p-2', ['name' => 'Anna']),
    ], [new EdgeWrite('PARENT_OF', 'p-1', 'p-2')])))->toThrow(GraphWriteRefused::class, 'visibility');

    expect(graphCounts())->toBe(['nodes' => 1, 'edges' => 0]);
});

it('refuses to write a Note node, which only the note pipeline writes', function () {
    $this->graph()->run('CREATE (:Person {id: "p-1", realm_id: 7, name: "Bas"})');

    expect(fn () => app(GraphWriter::class)->write(new GraphWrite(7, importProvenance(), [
        new NodeWrite('Note', 'n-1', ['text' => 'Secret']),
    ])))->toThrow(GraphWriteRefused::class, 'Note');

    expect(graphCounts())->toBe(['nodes' => 1, 'edges' => 0]);
});

it('writes a lone new node of a note-sourced write and links it to the note', function () {
    app(GraphWriter::class)->write(new GraphWrite(7, noteProvenance(), [new NodeWrite('Person', 'p-1', ['name' => 'Bas'])]));

    $rows = $this->graph()->run('MATCH (p:Person {id: "p-1"})-[m:MENTIONED_IN]->(n:Note {id: $id}) RETURN count(m) AS c', ['id' => WRITER_NOTE_ID]);

    expect($rows->first()->get('c'))->toBe(1)->and(graphCounts())->toBe(['nodes' => 2, 'edges' => 1]);
});

it('writes several writes in one call, each edge with its own import row', function () {
    app(GraphWriter::class)->writeAll([
        new GraphWrite(7, importProvenance(11), [new NodeWrite('Person', 'p-1', ['name' => 'Bas']), new NodeWrite('Artist', 'a-1', ['name' => 'Nova'])], [new EdgeWrite('LIKES', 'p-1', 'a-1')]),
        new GraphWrite(7, importProvenance(12), [new NodeWrite('Artist', 'a-2', ['name' => 'Delta Moth'])], [new EdgeWrite('LIKES', 'p-1', 'a-2')]),
    ]);

    $rows = [];

    foreach ($this->graph()->run('MATCH (:Person)-[r:LIKES]->(a:Artist) RETURN a.id AS artist, r.import_row_id AS row ORDER BY artist') as $row) {
        $rows[] = $row->toArray();
    }

    expect($rows)->toBe([['artist' => 'a-1', 'row' => 11], ['artist' => 'a-2', 'row' => 12]]);
});

it('writes nothing of any write when a later write is refused', function (GraphWrite $refused) {
    $this->graph()->run("CREATE (:Artist {id: 'other-realm', realm_id: 8, name: 'Elsewhere'})");
    $writes = [
        new GraphWrite(7, importProvenance(11), [new NodeWrite('Person', 'p-1', ['name' => 'Bas']), new NodeWrite('Artist', 'a-1', ['name' => 'Nova'])], [new EdgeWrite('LIKES', 'p-1', 'a-1')]),
        $refused,
    ];

    expect(fn () => app(GraphWriter::class)->writeAll($writes))->toThrow(Exception::class);

    expect(graphCounts())->toBe(['nodes' => 1, 'edges' => 0]);
})->with([
    'unknown type' => fn () => new GraphWrite(7, importProvenance(12), [], [new EdgeWrite('ADORES', 'p-1', 'a-1')]),
    'endpoint in another realm' => fn () => new GraphWrite(7, importProvenance(12), [], [new EdgeWrite('LIKES', 'p-1', 'other-realm')]),
]);

it('lets a later write refer to a node an earlier write of the same call created', function () {
    app(GraphWriter::class)->writeAll([
        new GraphWrite(7, importProvenance(11), [new NodeWrite('Person', 'p-1', ['name' => 'Bas']), new NodeWrite('Artist', 'a-1', ['name' => 'Nova'])], [new EdgeWrite('LIKES', 'p-1', 'a-1')]),
        new GraphWrite(7, importProvenance(12), [new NodeWrite('Work', 'w-1', ['title' => 'Night Signals'])], [new EdgeWrite('MADE', 'a-1', 'w-1')]),
    ]);

    expect(graphCounts())->toBe(['nodes' => 3, 'edges' => 2]);
});

it('writes nothing for an empty list of writes', function () {
    app(GraphWriter::class)->writeAll([]);

    expect(graphCounts())->toBe(['nodes' => 0, 'edges' => 0]);
});
