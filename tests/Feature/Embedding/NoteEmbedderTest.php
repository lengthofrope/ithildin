<?php

use App\ModelProviders\EmbeddingPurpose;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\ModelRole;
use App\Models\ModelRoleDefault;
use App\Models\Note;
use App\Notes\EmbeddingStatus;
use App\Notes\NoteEmbedder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

it('embeds the chunks as documents and writes them with the model, then marks the note embedded', function () {
    $note = Note::factory()->create(['text' => 'Anna lives in Utrecht.']);
    $model = ModelRoleDefault::where('role', ModelRole::Embeddings)->sole()->providerModel;

    app(NoteEmbedder::class)->embed($note);

    $request = $this->fakeModels()->embedRequests()[0];
    expect($request['inputs'])->toBe(['Anna lives in Utrecht.'])
        ->and($request['purpose'])->toBe(EmbeddingPurpose::Document);

    $chunk = $this->graph()->run('MATCH (k:NoteChunk)-[:CHUNK_OF]->(:Note {id: $id}) RETURN k', ['id' => $note->id])->first()->get('k');
    expect($chunk->getProperty('embedding_model_id'))->toBe($model->id)
        ->and($chunk->getProperty('embedding'))->toHaveCount($model->dimensions)
        ->and($chunk->getProperty('realm_id'))->toBe($note->realm_id);

    $embedding = $note->fresh()->embedding;
    expect($embedding->status)->toBe(EmbeddingStatus::Embedded)
        ->and($embedding->provider_model_id)->toBe($model->id)
        ->and($embedding->embedded_at)->not->toBeNull()
        ->and($embedding->realm_id)->toBe($note->realm_id)
        ->and($embedding->error)->toBeNull();
});

it('embeds every chunk of a long note in one call', function () {
    config()->set('ithildin.chunking', ['size' => 50, 'overlap' => 10]);
    $note = Note::factory()->create(['text' => implode(' ', array_fill(0, 60, 'garden'))]);

    app(NoteEmbedder::class)->embed($note);

    $inputs = $this->fakeModels()->embedRequests()[0]['inputs'];
    $stored = $this->graph()->run('MATCH (k:NoteChunk) RETURN count(k) AS c')->first()->get('c');
    expect(count($inputs))->toBeGreaterThan(1)->and($stored)->toBe(count($inputs));
});

it('lets an embedding failure through and leaves the graph and status untouched', function () {
    $note = Note::factory()->create();
    $this->fakeModels()->failEmbeddingsWith(new ModelHttpError(503, 'down'));

    expect(fn () => app(NoteEmbedder::class)->embed($note))->toThrow(ModelHttpError::class);
    expect($this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(0)
        ->and($note->fresh()->embedding)->toBeNull();
});

it('records a failure with its error', function () {
    $note = Note::factory()->create();

    app(NoteEmbedder::class)->markFailed($note, new RuntimeException('Ollama is down'), 3);

    $embedding = $note->fresh()->embedding;
    expect($embedding->status)->toBe(EmbeddingStatus::Failed)
        ->and($embedding->error)->toBe('Ollama is down')
        ->and($embedding->attempts)->toBe(3);
});

it('resets the attempts of an earlier failure when the embed succeeds', function () {
    $note = Note::factory()->create();
    app(NoteEmbedder::class)->markFailed($note, new RuntimeException('down'), 3);

    app(NoteEmbedder::class)->embed($note);

    $embedding = $note->fresh()->embedding;
    expect($embedding->status)->toBe(EmbeddingStatus::Embedded)->and($embedding->attempts)->toBe(0);
});
