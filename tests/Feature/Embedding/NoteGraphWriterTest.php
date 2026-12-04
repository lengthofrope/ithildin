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

it('prunes in-scope notes missing from PostgreSQL and chunks without a note, and keeps the rest', function () {
    [$a, $b] = [Note::factory()->create(), Note::factory()->create()];
    $writer = app(NoteGraphWriter::class);
    $writer->write($a, chunkPayloads(0), 1);
    $writer->write($b, chunkPayloads(0), 1);
    $this->graph()->run("CREATE (:Note {id: 'ghost-a', realm_id: \$realm})<-[:CHUNK_OF]-(:NoteChunk {id: 'ghost-a:0', note_id: 'ghost-a', realm_id: \$realm})", ['realm' => $a->realm_id]);
    $this->graph()->run("CREATE (:Note {id: 'ghost-b', realm_id: \$realm})", ['realm' => $b->realm_id]);
    $this->graph()->run("CREATE (:NoteChunk {id: 'lost:0', note_id: 'lost', realm_id: \$realm})", ['realm' => $a->realm_id]);

    $writer->prune($a->realm_id);

    $ids = fn (string $label) => $this->graph()->run("MATCH (n:{$label}) RETURN n.id AS id ORDER BY id")->map(fn ($row) => $row->get('id'))->toArray();
    expect($ids('Note'))->toEqualCanonicalizing([$a->id, $b->id, 'ghost-b'])
        ->and($ids('NoteChunk'))->toEqualCanonicalizing(["{$a->id}:0", "{$b->id}:0"]);
});

it('prunes nodes of no realm only without a realm option', function () {
    $note = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);
    $writer->write($note, chunkPayloads(0), 1);
    $this->graph()->run("CREATE (:Note {id: 'nowhere', realm_id: 999999})<-[:CHUNK_OF]-(:NoteChunk {id: 'nowhere:0', note_id: 'nowhere', realm_id: 999999})");
    $this->graph()->run("CREATE (:Note {id: 'nullrealm'})");

    $writer->prune($note->realm_id);
    expect($this->graph()->run('MATCH (n:Note) RETURN count(n) AS c')->first()->get('c'))->toBe(3);

    $writer->prune();
    expect($this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(2);
});

it('prunes an empty graph without error', function () {
    app(NoteGraphWriter::class)->prune();

    expect($this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(0);
});
