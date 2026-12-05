<?php

use App\Graph\NoteGraphWriter;
use App\Models\Note;
use App\Models\Realm;
use App\Notes\NoteEmbedder;
use App\Notes\RealmEmbedder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * The ids of the Note nodes in the graph, sorted.
 *
 * @return list<string>
 */
function noteNodeIds(): array
{
    $ids = collect(test()->graph()->run('MATCH (n:Note) RETURN n.id AS id'))->map(fn ($row) => $row->get('id'))->all();
    sort($ids);

    return $ids;
}

it('does nothing for a note that was withdrawn while its embed job was queued', function () {
    $note = Note::factory()->create();
    Note::query()->whereKey($note->id)->update(['withdrawn_at' => now()]);

    app(NoteEmbedder::class)->embed($note->refresh());

    expect($this->fakeModels()->embedRequests())->toBe([])
        ->and(noteNodeIds())->toBe([])
        ->and($note->fresh()->embedding)->toBeNull();
});

it('skips withdrawn notes when it embeds a realm', function () {
    $realm = Realm::factory()->create();
    $kept = Note::factory()->create(['realm_id' => $realm->id]);
    $withdrawn = Note::factory()->create(['realm_id' => $realm->id]);
    Note::query()->whereKey($withdrawn->id)->update(['withdrawn_at' => now()]);

    $result = app(RealmEmbedder::class)->embed($realm);

    expect($result)->toBe(['embedded' => 1, 'failed' => 0])
        ->and(noteNodeIds())->toBe([$kept->id]);
});

it('prunes the nodes of withdrawn notes as unbacked', function () {
    $kept = Note::factory()->create();
    $withdrawn = Note::factory()->create(['realm_id' => $kept->realm_id]);
    $chunks = [['position' => 0, 'start' => 0, 'length' => 4, 'embedding' => [1.0, 0.0]]];
    app(NoteGraphWriter::class)->write($kept, $chunks, 1);
    app(NoteGraphWriter::class)->write($withdrawn, $chunks, 1);
    Note::query()->whereKey($withdrawn->id)->update(['withdrawn_at' => now()]);

    app(NoteGraphWriter::class)->prune($kept->realm_id);

    expect(noteNodeIds())->toBe([$kept->id])
        ->and($this->graph()->run('MATCH (k:NoteChunk) RETURN count(k) AS c')->first()->get('c'))->toBe(1);
});

it('writes nothing for a stale note instance whose row was withdrawn after it was loaded', function () {
    $note = Note::factory()->create();
    Note::query()->whereKey($note->id)->update(['withdrawn_at' => now()]);

    app(NoteEmbedder::class)->embed($note);

    expect(noteNodeIds())->toBe([])
        ->and($this->graph()->run('MATCH (k:NoteChunk) RETURN count(k) AS c')->first()->get('c'))->toBe(0)
        ->and($note->fresh()->embedding)->toBeNull();
});
