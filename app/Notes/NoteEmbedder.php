<?php

namespace App\Notes;

use App\Graph\NoteGraphWriter;
use App\ModelProviders\EmbeddingsClient;
use App\ModelProviders\ModelClientFactory;
use App\Models\Note;
use App\Models\NoteEmbedding;
use App\Models\Realm;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Chunks a note, embeds the chunks with the realm's embeddings model (and the target of an open embedding switch) and writes them to the graph.
 */
class NoteEmbedder
{
    /**
     * @param ModelClientFactory $models The single entry point for model clients.
     * @param NoteGraphWriter $graph The graph write path for notes.
     */
    public function __construct(private readonly ModelClientFactory $models, private readonly NoteGraphWriter $graph)
    {
    }

    /**
     * Embed the note with the realm's embeddings model and mark it embedded; a failing model call propagates and changes nothing, and a withdrawn note is left alone. While the realm switches models the note is embedded with the switch's target as well; a failure there is reported and leaves the note embedded with the current model, and the switch job picks it up. Without an open switch the note's chunks of other models are stale and removed (ADR-024).
     */
    public function embed(Note $note): void
    {
        if ($note->withdrawn_at !== null) {
            return;
        }

        $client = $this->models->embeddings($note->realm);
        $this->embedAndWrite($note, $client, true);

        try {
            $pending = $this->models->pendingEmbeddings($note->realm);
        } catch (Throwable $failure) {
            report($failure);

            return;
        }

        if ($pending === null) {
            $this->graph->deleteNoteChunksExcept($note->id, $client->model()->id);

            return;
        }

        if ($pending->model()->id !== $client->model()->id) {
            $this->embedPending($note, $pending);
        }
    }

    /**
     * Embed the note with the target of the realm's open switch; a failure is reported and left to the switch job.
     */
    private function embedPending(Note $note, EmbeddingsClient $pending): void
    {
        try {
            $this->embedAndWrite($note, $pending, false);
        } catch (Throwable $failure) {
            report($failure);
        }
    }

    /**
     * Embed the note with the given client and write its chunks for that model, leaving the note's embedding status alone; used to embed a realm's notes with the target of an embedding switch.
     *
     * @throws Throwable when the model call or the graph write fails
     */
    public function embedWith(Note $note, EmbeddingsClient $client): void
    {
        if ($note->withdrawn_at === null) {
            $this->embedAndWrite($note, $client, false);
        }
    }

    /**
     * Chunk and embed the note, then write the chunks and, when asked, the status record.
     *
     * The model call runs outside any lock. The graph write and the status record then run in one transaction that first re-reads the note with a share lock and only a note that is not withdrawn; `WordImportUndo::undo()` withdraws in its own transaction before it deletes the graph nodes, so an embed that commits first is cleaned up by the undo and an embed that comes after finds the note withdrawn and writes nothing.
     */
    private function embedAndWrite(Note $note, EmbeddingsClient $client, bool $record): void
    {
        $chunks = (new Chunker((int) config('ithildin.chunking.size'), (int) config('ithildin.chunking.overlap')))->chunk($note->text);

        $vectors = $client->embedDocuments(array_map(
            fn (array $chunk): string => mb_substr($note->text, $chunk['start'], $chunk['length']),
            $chunks,
        ));

        DB::transaction(function () use ($note, $chunks, $vectors, $client, $record): void {
            if (Note::query()->whereKey($note->id)->whereNull('withdrawn_at')->sharedLock()->value('id') === null) {
                return;
            }

            $this->graph->write($note, array_map(
                fn (array $chunk, array $vector): array => [...$chunk, 'embedding' => $vector],
                $chunks,
                $vectors,
            ), $client->model()->id);

            if ($record) {
                $this->record($note, [
                    'status' => EmbeddingStatus::Embedded,
                    'provider_model_id' => $client->model()->id,
                    'error' => null,
                    'attempts' => 0,
                    'embedded_at' => now(),
                ]);
            }
        });
    }

    /**
     * The realm's notes that are not withdrawn and have no chunks of the model yet, oldest first.
     *
     * @return Collection<int, Note>
     */
    public function notesWithout(Realm $realm, int $embeddingModelId): Collection
    {
        $embedded = array_flip($this->graph->noteIdsWithChunksOf($realm->id, $embeddingModelId));

        return Note::query()
            ->where('realm_id', $realm->id)
            ->whereNull('withdrawn_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->reject(fn (Note $note): bool => isset($embedded[$note->id]))
            ->values();
    }

    /**
     * How many notes of the realm are not withdrawn.
     */
    public function countNotes(Realm $realm): int
    {
        return Note::query()->where('realm_id', $realm->id)->whereNull('withdrawn_at')->count();
    }

    /**
     * Mark every note of the realm that is not withdrawn embedded with the model, once the realm has moved to it.
     */
    public function adopt(Realm $realm, int $embeddingModelId): void
    {
        foreach (Note::query()->where('realm_id', $realm->id)->whereNull('withdrawn_at')->cursor() as $note) {
            $this->record($note, [
                'status' => EmbeddingStatus::Embedded,
                'provider_model_id' => $embeddingModelId,
                'error' => null,
                'attempts' => 0,
                'embedded_at' => now(),
            ]);
        }
    }

    /**
     * Record that embedding gave up, with the error and the number of attempts made.
     */
    public function markFailed(Note $note, Throwable $failure, int $attempts): void
    {
        $this->record($note, [
            'status' => EmbeddingStatus::Failed,
            'error' => $failure->getMessage(),
            'attempts' => $attempts,
        ]);
    }

    /**
     * Create or update the note's status row.
     *
     * @param array<string, mixed> $values
     */
    private function record(Note $note, array $values): void
    {
        NoteEmbedding::query()->updateOrCreate(
            ['note_id' => $note->id],
            ['realm_id' => $note->realm_id, ...$values],
        );
    }
}
