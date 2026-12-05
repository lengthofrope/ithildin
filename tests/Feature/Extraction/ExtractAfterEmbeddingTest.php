<?php

use App\Extraction\ExtractionStatus;
use App\Extraction\ExtractNote;
use App\Graph\GraphSchema;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\NoteEmbedding;
use App\Models\Realm;
use App\Models\User;
use App\Notes\EmbeddingStatus;
use App\Notes\EmbedNote;
use App\Notes\NoteCapture;
use App\Notes\NoteEmbedder;
use App\Notes\NoteOrigin;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

/**
 * A note of the given origin in the test realm.
 */
function noteWithOrigin(NoteOrigin $origin): Note
{
    return Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->author->id, 'origin' => $origin, 'text' => 'Anna likes Björk']);
}

it('queues an extraction after embedding a captured or imported note', function (NoteOrigin $origin) {
    Queue::fake();
    $note = noteWithOrigin($origin);

    (new EmbedNote($note->id))->handle(app(NoteEmbedder::class));

    $extraction = Extraction::query()->where('note_id', $note->id)->sole();
    expect($extraction->status)->toBe(ExtractionStatus::Queued)->and($extraction->realm_id)->toBe($this->realm->id);
    Queue::assertPushedOn('extraction', ExtractNote::class, fn (ExtractNote $job) => $job->extractionId === $extraction->id && $job->afterCommit === true);
})->with([NoteOrigin::Capture, NoteOrigin::Import]);

it('does not queue an extraction for a manual note, whose facts were entered by hand', function () {
    Queue::fake();
    $note = noteWithOrigin(NoteOrigin::Manual);

    (new EmbedNote($note->id))->handle(app(NoteEmbedder::class));

    expect(Extraction::count())->toBe(0);
    Queue::assertNotPushed(ExtractNote::class);
});

it('does not queue an extraction when embedding fails', function () {
    Queue::fake();
    $note = noteWithOrigin(NoteOrigin::Capture);
    $this->fakeModels()->failEmbeddingsWith(new ModelHttpError(503));

    expect(fn () => (new EmbedNote($note->id))->handle(app(NoteEmbedder::class)))->toThrow(ModelHttpError::class);
    expect(Extraction::count())->toBe(0);
    Queue::assertNotPushed(ExtractNote::class);
});

it('does not queue a second extraction when the note is embedded again', function () {
    Queue::fake();
    $note = noteWithOrigin(NoteOrigin::Capture);

    (new EmbedNote($note->id))->handle(app(NoteEmbedder::class));
    (new EmbedNote($note->id))->handle(app(NoteEmbedder::class));

    expect(Extraction::count())->toBe(1);
    Queue::assertPushed(ExtractNote::class, 1);
});

it('reports a failing extraction dispatch and keeps the note embedded', function () {
    Exceptions::fake();
    $note = noteWithOrigin(NoteOrigin::Capture);
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down'));

    (new EmbedNote($note->id))->handle(app(NoteEmbedder::class));

    expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Embedded)
        ->and(Extraction::sole()->status)->toBe(ExtractionStatus::Failed)
        ->and(Extraction::sole()->error)->toBe('redis down');
    Exceptions::assertReported(RuntimeException::class);
});

it('proposes facts for a captured note without writing them to the graph', function () {
    $this->fakeModels()->replyWith(json_encode([
        'nodes' => [
            ['key' => 'anna', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Anna']],
            ['key' => 'bjork', 'id' => null, 'label' => 'Artist', 'properties' => ['name' => 'Björk']],
        ],
        'edges' => [['from' => 'anna', 'type' => 'LIKES', 'to' => 'bjork', 'valid_from' => null, 'confidence' => 0.8]],
        'new_types' => [],
    ]));

    $note = app(NoteCapture::class)->capture($this->author, $this->realm, 'Anna likes Björk')->note;

    $entities = $this->graph()->run('MATCH (n) WHERE NOT n:Note AND NOT n:NoteChunk RETURN count(n) AS count')->first()->get('count');
    $extraction = Extraction::query()->where('note_id', $note->id)->sole();
    expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Embedded)
        ->and($extraction->status)->toBe(ExtractionStatus::Proposed)
        ->and($extraction->items()->count())->toBe(3)
        ->and($entities)->toBe(0);
});

it('does not queue an extraction for a withdrawn note', function () {
    Queue::fake();
    $note = noteWithOrigin(NoteOrigin::Capture);
    Note::query()->whereKey($note->id)->update(['withdrawn_at' => now()]);

    (new EmbedNote($note->id))->handle(app(NoteEmbedder::class));

    expect(Extraction::count())->toBe(0);
    Queue::assertNotPushed(ExtractNote::class);
});

it('does not queue an extraction for a note withdrawn while it was being embedded', function () {
    Queue::fake();
    $note = noteWithOrigin(NoteOrigin::Capture);
    NoteEmbedding::saved(fn (NoteEmbedding $embedding) => Note::query()->whereKey($embedding->note_id)->update(['withdrawn_at' => now()]));

    (new EmbedNote($note->id))->handle(app(NoteEmbedder::class));

    expect(Extraction::count())->toBe(0);
    Queue::assertNotPushed(ExtractNote::class);
});
