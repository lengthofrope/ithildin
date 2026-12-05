<?php

namespace App\Notes;

use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * The single write path for captured notes: validates, checks the write right in the realm (for a correction of a fact about oneself only access to the realm, as every role may correct) and is idempotent per author and client id.
 */
class NoteCapture
{
    public const MAX_LENGTH = 20000;

    /**
     * @param RealmAccess $access the rule for who may be in and write to which realm
     */
    public function __construct(private readonly RealmAccess $access)
    {
    }

    /**
     * Create a note in the realm, or return the author's existing note for a known client id.
     *
     * @param array<string, mixed>|null $metadata
     *
     * @throws InvalidArgumentException when the origin is import without an import batch id, or another origin with one
     * @throws AuthorizationException when the user may not write notes in the realm, or for a correction note may not be in it
     * @throws ValidationException when the text is empty or too long
     * @throws InvalidArgumentException when the import batch is not one of the realm
     */
    public function capture(
        User $author,
        Realm $realm,
        string $text,
        NoteVisibility $visibility = NoteVisibility::Shared,
        ?string $clientId = null,
        NoteOrigin $origin = NoteOrigin::Capture,
        ?int $importBatchId = null,
        ?array $metadata = null,
    ): CaptureResult {
        if (($origin === NoteOrigin::Import) !== ($importBatchId !== null)) {
            throw new InvalidArgumentException('A note has an import batch id if and only if its origin is import.');
        }

        $allowed = $origin === NoteOrigin::Correction ? $this->access->allows($author, $realm) : $this->access->mayWrite($author, $realm);

        if (! $allowed) {
            throw new AuthorizationException('You may not write notes in this realm.');
        }

        Validator::make(['text' => $text], ['text' => ['required', 'string', 'max:'.self::MAX_LENGTH]])->validate();

        $this->assertBatchInRealm($importBatchId, $realm);

        $existing = $this->existing($author, $clientId);

        if ($existing !== null) {
            $this->dispatchIfPending($existing);

            return new CaptureResult($existing, false);
        }

        try {
            $note = DB::transaction(fn (): Note => Note::create([
                'realm_id' => $realm->id,
                'author_id' => $author->id,
                'text' => $text,
                'visibility' => $visibility,
                'origin' => $origin,
                'client_id' => $clientId,
                'import_batch_id' => $importBatchId,
                'metadata' => $metadata,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            $replayed = $this->existing($author, $clientId) ?? throw $exception;
            $this->dispatchIfPending($replayed);

            return new CaptureResult($replayed, false);
        }

        $this->dispatchEmbedding($note);

        return new CaptureResult($note, true);
    }

    /**
     * Refuse an import batch that does not belong to the realm, so a note never links to a batch across realms.
     *
     * @throws InvalidArgumentException when the batch is missing or lives in another realm
     */
    private function assertBatchInRealm(?int $importBatchId, Realm $realm): void
    {
        if ($importBatchId !== null && ! ImportBatch::query()->whereKey($importBatchId)->where('realm_id', $realm->id)->exists()) {
            throw new InvalidArgumentException("Import batch [{$importBatchId}] is not in realm [{$realm->id}].");
        }
    }

    /**
     * Queue the embedding of a replayed note unless it was already embedded or failed.
     */
    private function dispatchIfPending(Note $note): void
    {
        if ($note->embeddingStatus() === EmbeddingStatus::Pending) {
            $this->dispatchEmbedding($note);
        }
    }

    /**
     * Queue the embedding of the note; a failing queue is reported and never fails the committed capture.
     */
    private function dispatchEmbedding(Note $note): void
    {
        try {
            EmbedNote::dispatch($note->id);
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    /**
     * The author's note for the client id, if one was captured before.
     */
    private function existing(User $author, ?string $clientId): ?Note
    {
        return $clientId === null
            ? null
            : Note::where('author_id', $author->id)->where('client_id', $clientId)->first();
    }
}
