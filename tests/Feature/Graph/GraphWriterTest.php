<?php

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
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
