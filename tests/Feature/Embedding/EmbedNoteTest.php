<?php

use App\ModelProviders\Exceptions\ModelHttpError;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\EmbedNote;
use App\Notes\EmbeddingStatus;
use App\Notes\NoteCapture;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        ->and($embedding->attempts)->toBe(3);
});

it('dispatches the job for a captured note only after the commit', function () {
    Queue::fake();
    [$user, $realm] = embeddingMember();

    $result = app(NoteCapture::class)->capture($user, $realm, 'Hello', clientId: 'c1');

    Queue::assertPushed(EmbedNote::class, fn (EmbedNote $job) => $job->noteId === $result->note->id && $job->afterCommit === true);
});

it('does not dispatch again for a replayed client id', function () {
    Queue::fake();
    [$user, $realm] = embeddingMember();
    $capture = app(NoteCapture::class);

    $capture->capture($user, $realm, 'Hello', clientId: 'c1');
    $capture->capture($user, $realm, 'Hello', clientId: 'c1');

    Queue::assertPushed(EmbedNote::class, 1);
});

it('does not dispatch when the capture is rejected', function () {
    Queue::fake();
    [$user, $realm] = embeddingMember();

    expect(fn () => app(NoteCapture::class)->capture($user, $realm, '   '))->toThrow(Illuminate\Validation\ValidationException::class);
    Queue::assertNothingPushed();
});
