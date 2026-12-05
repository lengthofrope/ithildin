<?php

use App\Graph\NoteGraphWriter;
use App\Models\Note;
use App\Models\Realm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * Chunk payloads for the given positions with a fixed embedding.
 *
 * @return list<array{position: int, start: int, length: int, embedding: list<float>}>
 */
function perModelChunks(int ...$positions): array
{
    return array_map(fn (int $position) => [
        'position' => $position,
        'start' => $position * 10,
        'length' => 10,
        'embedding' => [0.5, (float) $position],
    ], $positions);
}

/**
 * The chunk ids of the note, sorted.
 *
 * @return list<string>
 */
function perModelChunkIds(string $noteId): array
{
    return collect(test()->graph()->run(
        'MATCH (k:NoteChunk)-[:CHUNK_OF]->(:Note {id: $id}) RETURN k.id AS id ORDER BY id',
        ['id' => $noteId],
    ))->map(fn ($row) => $row->get('id'))->all();
}

it('names chunks after the note, the model and the position', function () {
    $note = Note::factory()->create();

    app(NoteGraphWriter::class)->write($note, perModelChunks(0, 1), 7);

    expect(perModelChunkIds($note->id))->toBe(["{$note->id}:7:0", "{$note->id}:7:1"]);
});

it('keeps the chunks of another model when it writes a model', function () {
    $note = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);

    $writer->write($note, perModelChunks(0, 1), 1);
    $writer->write($note, perModelChunks(0), 2);

    expect(perModelChunkIds($note->id))->toBe(["{$note->id}:1:0", "{$note->id}:1:1", "{$note->id}:2:0"]);
});

it('replaces only the chunks of the model it writes', function () {
    $note = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);

    $writer->write($note, perModelChunks(0, 1, 2), 1);
    $writer->write($note, perModelChunks(0), 2);
    $writer->write($note, perModelChunks(0), 1);

    expect(perModelChunkIds($note->id))->toBe(["{$note->id}:1:0", "{$note->id}:2:0"]);
});

it('replaces a chunk written before ids carried the model', function () {
    $note = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);
    $writer->write($note, perModelChunks(0), 1);
    $this->graph()->run('MATCH (k:NoteChunk {note_id: $id}) SET k.id = $id + ":0"', ['id' => $note->id]);

    $writer->write($note, perModelChunks(0), 1);

    expect(perModelChunkIds($note->id))->toBe(["{$note->id}:1:0"]);
});

it('lists the notes of a realm that have chunks of a model', function () {
    $realm = Realm::factory()->create();
    [$first, $second, $third] = Note::factory()->count(3)->create(['realm_id' => $realm->id]);
    $elsewhere = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);
    $writer->write($first, perModelChunks(0, 1), 2);
    $writer->write($second, perModelChunks(0), 1);
    $writer->write($third, perModelChunks(0), 2);
    $writer->write($elsewhere, perModelChunks(0), 2);

    expect(collect($writer->noteIdsWithChunksOf($realm->id, 2))->sort()->values()->all())
        ->toBe(collect([$first->id, $third->id])->sort()->values()->all());
});

it('deletes the chunks of other models in the realm only', function () {
    $realm = Realm::factory()->create();
    $note = Note::factory()->create(['realm_id' => $realm->id]);
    $elsewhere = Note::factory()->create();
    $writer = app(NoteGraphWriter::class);
    $writer->write($note, perModelChunks(0), 1);
    $writer->write($note, perModelChunks(0), 2);
    $writer->write($elsewhere, perModelChunks(0), 1);

    $writer->deleteChunksExcept($realm->id, 2);

    expect(perModelChunkIds($note->id))->toBe(["{$note->id}:2:0"])
        ->and(perModelChunkIds($elsewhere->id))->toBe(["{$elsewhere->id}:1:0"])
        ->and($this->graph()->run('MATCH (n:Note {id: $id}) RETURN count(n) AS c', ['id' => $note->id])->first()->get('c'))->toBe(1);
});

it('deletes the chunks of other models of one note only', function () {
    [$note, $other] = Note::factory()->count(2)->create();
    $writer = app(NoteGraphWriter::class);
    $writer->write($note, perModelChunks(0), 1);
    $writer->write($note, perModelChunks(0), 2);
    $writer->write($other, perModelChunks(0), 1);

    $writer->deleteNoteChunksExcept($note->id, 2);

    expect(perModelChunkIds($note->id))->toBe(["{$note->id}:2:0"])
        ->and(perModelChunkIds($other->id))->toBe(["{$other->id}:1:0"]);
});
