<?php

namespace App\Notes;

use App\Models\Note;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queued job that embeds one note and writes it to the graph; retried, then marks the note failed.
 */
class EmbedNote implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param string $noteId The note to embed.
     */
    public function __construct(public readonly string $noteId)
    {
        $this->afterCommit();
    }

    /**
     * Seconds to wait before the second and third attempt.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60];
    }

    /**
     * Embed the note; a failing call throws so the queue retries.
     */
    public function handle(NoteEmbedder $embedder): void
    {
        $embedder->embed(Note::query()->findOrFail($this->noteId));
    }

    /**
     * Record the failure after the last try.
     */
    public function failed(Throwable $failure): void
    {
        $note = Note::query()->find($this->noteId);

        if ($note !== null) {
            app(NoteEmbedder::class)->markFailed($note, $failure, $this->attempts());
        }
    }
}
