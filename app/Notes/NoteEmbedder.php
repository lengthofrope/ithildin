<?php

namespace App\Notes;

use App\Graph\NoteGraphWriter;
use App\ModelProviders\ModelClientFactory;
use App\Models\Note;
use App\Models\NoteEmbedding;
use Throwable;

/**
 * Chunks a note, embeds the chunks with the realm's embeddings model and writes them to the graph.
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
     * Embed the note and mark it embedded; a failing model call propagates and changes nothing, and a withdrawn note is left alone.
     */
    public function embed(Note $note): void
    {
        if ($note->withdrawn_at !== null) {
            return;
        }

        $client = $this->models->embeddings($note->realm);
        $chunks = (new Chunker((int) config('ithildin.chunking.size'), (int) config('ithildin.chunking.overlap')))->chunk($note->text);

        $vectors = $client->embedDocuments(array_map(
            fn (array $chunk): string => mb_substr($note->text, $chunk['start'], $chunk['length']),
            $chunks,
        ));

        $this->graph->write($note, array_map(
            fn (array $chunk, array $vector): array => [...$chunk, 'embedding' => $vector],
            $chunks,
            $vectors,
        ), $client->model()->id);

        $this->record($note, [
            'status' => EmbeddingStatus::Embedded,
            'provider_model_id' => $client->model()->id,
            'error' => null,
            'attempts' => 0,
            'embedded_at' => now(),
        ]);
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
