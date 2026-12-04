<?php

use App\Graph\NoteGraphWriter;
use App\Models\Note;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Chunk payloads with a fixed embedding for the given positions.
 *
 * @return list<array{position: int, start: int, length: int, embedding: list<float>}>
 */
function chunkPayloads(int ...$positions): array
{
    return array_map(fn (int $position) => [
        'position' => $position,
        'start' => $position * 10,
        'length' => 10,
        'embedding' => [0.5, 0.25, (float) $position],
    ], $positions);
}

it('merges the note node with its metadata and chunk nodes carrying the copied scope', function () {
    $note = Note::factory()->private()->create();

    app(NoteGraphWriter::class)->write($note, chunkPayloads(0, 1), 7);

    $noteNode = $this->graph()->run('MATCH (n:Note {id: $id}) RETURN n', ['id' => $note->id])->first()->get('n');
    expect($noteNode->getProperty('realm_id'))->toBe($note->realm_id)
        ->and($noteNode->getProperty('author_id'))->toBe($note->author_id)
        ->and($noteNode->getProperty('visibility'))->toBe('private')
        ->and($noteNode->getProperty('created_at'))->toBeString();

    $rows = $this->graph()->run(
        'MATCH (k:NoteChunk)-[:CHUNK_OF]->(:Note {id: $id}) RETURN k ORDER BY k.position',
        ['id' => $note->id],
    );
    expect($rows)->toHaveCount(2);

    $chunk = $rows->first()->get('k');
    expect($chunk->getProperty('note_id'))->toBe($note->id)
        ->and($chunk->getProperty('realm_id'))->toBe($note->realm_id)
        ->and($chunk->getProperty('author_id'))->toBe($note->author_id)
        ->and($chunk->getProperty('visibility'))->toBe('private')
        ->and($chunk->getProperty('start'))->toBe(0)
        ->and($chunk->getProperty('length'))->toBe(10)
        ->and($chunk->getProperty('embedding_model_id'))->toBe(7)
        ->and($chunk->getProperty('embedding')->toArray())->toBe([0.5, 0.25, 0.0]);
});

it('leaves one note node and one set of chunks when the same note is written twice', function () {
    $note = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);

    $writer->write($note, chunkPayloads(0, 1), 1);
    $writer->write($note, chunkPayloads(0, 1), 1);

    expect($this->graph()->run('MATCH (n:Note) RETURN count(n) AS c')->first()->get('c'))->toBe(1)
        ->and($this->graph()->run('MATCH (k:NoteChunk) RETURN count(k) AS c')->first()->get('c'))->toBe(2);
});

it('replaces the chunks of a note and leaves other notes alone', function () {
    [$note, $other] = [Note::factory()->create(), Note::factory()->create()];
    $writer = app(NoteGraphWriter::class);

    $writer->write($other, chunkPayloads(0), 1);
    $writer->write($note, chunkPayloads(0, 1, 2), 1);
    $writer->write($note, chunkPayloads(0), 2);

    $models = $this->graph()->run(
        'MATCH (k:NoteChunk)-[:CHUNK_OF]->(:Note {id: $id}) RETURN k.embedding_model_id AS model',
        ['id' => $note->id],
    );
    expect($models)->toHaveCount(1)->and($models->first()->get('model'))->toBe(2)
        ->and($this->graph()->run('MATCH (k:NoteChunk) RETURN count(k) AS c')->first()->get('c'))->toBe(2);
});

it('keeps the previous graph state when the write fails', function () {
    $note = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);
    $writer->write($note, chunkPayloads(0, 1), 1);

    $broken = chunkPayloads(0);
    $broken[0]['embedding'] = [['nested' => 'map']];

    expect(fn () => $writer->write($note, $broken, 2))->toThrow(Laudis\Neo4j\Exception\Neo4jException::class);
    expect($this->graph()->run('MATCH (k:NoteChunk) RETURN count(k) AS c')->first()->get('c'))->toBe(2);
});

it('removes the note and chunk nodes of a scope', function () {
    [$a, $b] = [Note::factory()->create(), Note::factory()->create()];
    $writer = app(NoteGraphWriter::class);
    $writer->write($a, chunkPayloads(0), 1);
    $writer->write($b, chunkPayloads(0), 1);

    $writer->clear($a->realm_id);

    expect($this->graph()->run('MATCH (n:Note) RETURN n.id AS id')->map(fn ($row) => $row->get('id'))->toArray())->toBe([$b->id])
        ->and($this->graph()->run('MATCH (k:NoteChunk) RETURN count(k) AS c')->first()->get('c'))->toBe(1);

    $writer->clear();

    expect($this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(0);
});
