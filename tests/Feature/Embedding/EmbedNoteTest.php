<?php

use App\ModelProviders\Exceptions\ModelHttpError;
use App\Models\Note;
use App\Models\NoteEmbedding;
use App\Models\Realm;
use App\Models\User;
use App\Notes\EmbedNote;
use App\Notes\EmbeddingStatus;
use App\Notes\NoteCapture;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A member of a fresh realm.
 *
 * @return array{0: User, 1: Realm}
 */
function embeddingMember(): array
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);

    return [$user, $realm];
}

it('embeds the note when the job runs', function () {
    $note = Note::factory()->create();

    (new EmbedNote($note->id))->handle(app(App\Notes\NoteEmbedder::class));

    expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Embedded);
});

it('retries a failing call three times with a backoff', function () {
    $job = new EmbedNote('any');

    expect($job->tries)->toBe(3)->and($job->backoff())->toBe([10, 60]);
});

it('lets a failing embedding call fail the attempt so the queue retries it', function () {
    $note = Note::factory()->create();
    $this->fakeModels()->failEmbeddingsWith(new ModelHttpError(503));

    expect(fn () => (new EmbedNote($note->id))->handle(app(App\Notes\NoteEmbedder::class)))->toThrow(ModelHttpError::class);
    expect($note->fresh()->embeddingStatus())->toBe(EmbeddingStatus::Pending);
});

it('marks the note failed with the error after the last try', function () {
    $note = Note::factory()->create();

    (new EmbedNote($note->id))->failed(new ModelHttpError(503, 'unavailable'));

    $embedding = $note->fresh()->embedding;
    expect($embedding->status)->toBe(EmbeddingStatus::Failed)
        ->and($embedding->error)->toContain('503')
        ->and($embedding->attempts)->toBe(1);
});

it('records the attempt count the queue reports when the job fails', function () {
    $note = Note::factory()->create();
    $queueJob = Mockery::mock(Illuminate\Contracts\Queue\Job::class);
    $queueJob->shouldReceive('attempts')->andReturn(2);
    $job = new EmbedNote($note->id);
    $job->setJob($queueJob);

    $job->failed(new ModelHttpError(503, 'unavailable'));

    expect($note->fresh()->embedding->attempts)->toBe(2);
});

it('dispatches the job for a captured note only after the commit', function () {
    Queue::fake();
    [$user, $realm] = embeddingMember();

    $result = app(NoteCapture::class)->capture($user, $realm, 'Hello', clientId: 'c1');

    Queue::assertPushed(EmbedNote::class, fn (EmbedNote $job) => $job->noteId === $result->note->id && $job->afterCommit === true);
});

it('dispatches again for a replayed client id while the note is still pending', function () {
    Queue::fake();
    [$user, $realm] = embeddingMember();
    $capture = app(NoteCapture::class);

    $capture->capture($user, $realm, 'Hello', clientId: 'c1');
    $replay = $capture->capture($user, $realm, 'Hello', clientId: 'c1');

    expect($replay->created)->toBeFalse();
    Queue::assertPushed(EmbedNote::class, 2);
});

it('dispatches nothing for a replayed note that is embedded or failed', function (EmbeddingStatus $status) {
    Queue::fake();
    [$user, $realm] = embeddingMember();
    $capture = app(NoteCapture::class);
    $note = $capture->capture($user, $realm, 'Hello', clientId: 'c1')->note;
    NoteEmbedding::create(['note_id' => $note->id, 'realm_id' => $realm->id, 'status' => $status]);

    $capture->capture($user, $realm, 'Hello', clientId: 'c1');

    Queue::assertPushed(EmbedNote::class, 1);
})->with([EmbeddingStatus::Embedded, EmbeddingStatus::Failed]);

it('dispatches again when the unique-violation fallback finds a pending note', function () {
    Queue::fake();
    [$user, $realm] = embeddingMember();
    $existing = null;
    DB::listen(function (QueryExecuted $query) use (&$existing, $realm, $user): void {
        if ($existing === null && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"notes"')) {
            $existing = Note::factory()->create(['realm_id' => $realm->id, 'author_id' => $user->id, 'client_id' => 'c1']);
        }
    });
    $capture = app(NoteCapture::class);

    $result = $capture->capture($user, $realm, 'Hello', clientId: 'c1');

    expect($result->note->id)->toBe($existing->id)->and($result->created)->toBeFalse();
    Queue::assertPushed(EmbedNote::class, fn (EmbedNote $job) => $job->noteId === $existing->id);
});

it('reports a failing dispatch and still returns the committed note', function () {
    Exceptions::fake();
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down'));
    [$user, $realm] = embeddingMember();

    $result = app(NoteCapture::class)->capture($user, $realm, 'Hello', clientId: 'c1');

    expect($result->created)->toBeTrue()->and(Note::find($result->note->id))->not->toBeNull();
    Exceptions::assertReported(RuntimeException::class);
});

it('does not dispatch when the capture is rejected', function () {
    Queue::fake();
    [$user, $realm] = embeddingMember();

    expect(fn () => app(NoteCapture::class)->capture($user, $realm, '   '))->toThrow(Illuminate\Validation\ValidationException::class);
    Queue::assertNothingPushed();
});
