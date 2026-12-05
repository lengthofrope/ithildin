<?php

namespace App\Notes;

use App\Extraction\Extractor;
use App\Models\Extraction;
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
     * Embed the note, then queue its first extraction when it was captured or imported and is not withdrawn; a failing call throws so the queue retries.
     */
    public function handle(NoteEmbedder $embedder): void
    {
        $note = Note::query()->findOrFail($this->noteId);
        $embedder->embed($note);
        $note->refresh();

        if ($note->withdrawn_at === null && in_array($note->origin, [NoteOrigin::Capture, NoteOrigin::Import], true)) {
            $this->queueExtraction($note);
        }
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

    /**
     * Queue the note's first extraction; a failing dispatch is reported and never fails the embedding that already succeeded.
     */
    private function queueExtraction(Note $note): void
    {
        if (Extraction::query()->where('note_id', $note->id)->exists()) {
            return;
        }

        try {
            app(Extractor::class)->queue($note);
        } catch (Throwable $failure) {
            report($failure);
        }
    }
}
