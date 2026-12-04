<?php

use App\ModelProviders\Exceptions\ModelHttpError;
use App\Models\Note;
use App\Models\Realm;
use App\Notes\EmbeddingStatus;
use App\Notes\NoteEmbedder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * The graph as comparable data: every node id with its label and chunk offsets and embedding.
 *
 * @return list<string>
 */
function graphSnapshot(): array
{
    $rows = test()->graph()->run(
        'MATCH (n) WHERE n:Note OR n:NoteChunk RETURN labels(n)[0] AS label, n.id AS id, n.realm_id AS realm, n.start AS start, n.length AS length, n.embedding_model_id AS model, n.embedding AS embedding ORDER BY id',
    );

    return collect($rows)->map(fn ($row) => json_encode([
        $row->get('label'), $row->get('id'), $row->get('realm'), $row->get('start'), $row->get('length'), $row->get('model'),
        $row->get('embedding')?->toArray(),
    ]))->all();
}

it('rebuilds the graph from the notes in PostgreSQL and gives the same graph when run twice', function () {
    $notes = Note::factory()->count(3)->create();

    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();
    $first = graphSnapshot();

    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();

    expect($first)->toHaveCount(6)->and(graphSnapshot())->toBe($first);
    foreach ($notes as $note) {
        expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Embedded);
    }
});

it('removes graph nodes that no note backs', function () {
    Note::factory()->create();
    $this->graph()->run("CREATE (:Note {id: 'ghost', realm_id: 1})<-[:CHUNK_OF]-(:NoteChunk {id: 'ghost:0', realm_id: 1})");

    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();

    expect($this->graph()->run("MATCH (n {id: 'ghost'}) RETURN count(n) AS c")->first()->get('c'))->toBe(0);
});

it('leaves the other realms alone when a realm is given', function () {
    [$a, $b] = [Realm::factory()->create(), Realm::factory()->create()];
    $noteA = Note::factory()->create(['realm_id' => $a->id]);
    $noteB = Note::factory()->create(['realm_id' => $b->id]);
    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();
    $this->graph()->run('MATCH (k:NoteChunk {realm_id: $realm}) SET k.marker = true', ['realm' => $b->id]);

    $this->artisan('ithildin:rebuild-notes', ['--realm' => $a->id])->assertSuccessful();

    $marked = $this->graph()->run('MATCH (k:NoteChunk) WHERE k.marker = true RETURN k.note_id AS id')->first()->get('id');
    expect($marked)->toBe($noteB->id)
        ->and($this->graph()->run('MATCH (n:Note {id: $id}) RETURN count(n) AS c', ['id' => $noteA->id])->first()->get('c'))->toBe(1);
});

it('fails for an unknown realm without touching the graph', function () {
    Note::factory()->create();
    app(NoteEmbedder::class)->embed(Note::first());

    $this->artisan('ithildin:rebuild-notes', ['--realm' => 9999])->assertFailed();

    expect(graphSnapshot())->toHaveCount(2);
});

it('fails for a realm option that is not an id without touching the graph', function () {
    Note::factory()->create();
    app(NoteEmbedder::class)->embed(Note::first());

    $this->artisan('ithildin:rebuild-notes', ['--realm' => 'home'])->assertFailed();

    expect(graphSnapshot())->toHaveCount(2);
});

it('reports notes that fail to embed, marks them failed and exits with an error', function () {
    $note = Note::factory()->create();
    $this->fakeModels()->failEmbeddingsWith(new ModelHttpError(503));

    $this->artisan('ithildin:rebuild-notes')->assertFailed();

    expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Failed);
});

it('keeps the old nodes of a note whose re-embed fails', function () {
    $note = Note::factory()->create();
    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();
    $before = graphSnapshot();
    $this->fakeModels()->failEmbeddingsWith(new ModelHttpError(503));

    $this->artisan('ithildin:rebuild-notes')->assertFailed();

    expect(graphSnapshot())->toBe($before)->and($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Failed);
});

it('prunes ghosts even when notes fail and still exits with an error', function () {
    Note::factory()->create();
    $this->graph()->run("CREATE (:Note {id: 'ghost', realm_id: 1})<-[:CHUNK_OF]-(:NoteChunk {id: 'ghost:0', realm_id: 1})");
    $this->fakeModels()->failEmbeddingsWith(new ModelHttpError(503));

    $this->artisan('ithildin:rebuild-notes')->assertFailed();

    expect($this->graph()->run("MATCH (n {id: 'ghost'}) RETURN count(n) AS c")->first()->get('c'))->toBe(0);
});

it('rebuilds an empty graph', function () {
    $this->artisan('ithildin:rebuild-notes')->assertSuccessful();

    expect(graphSnapshot())->toBe([]);
});
