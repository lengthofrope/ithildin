<?php

namespace App\Extraction;

use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Notes\NoteOrigin;
use Throwable;

/**
 * Queues a new extraction for the notes of a realm that went through extraction: captured and imported notes that are not withdrawn and have no queued, running or proposed extraction.
 */
class Reextraction
{
    /**
     * @param Extractor $extractor creates and dispatches each new extraction
     */
    public function __construct(private readonly Extractor $extractor)
    {
    }

    /**
     * Queue one extraction per note without open work and supersede that note's failed extractions; a note with a queued, running or proposed extraction is skipped; a failing dispatch is reported, leaves that extraction failed and does not stop the others.
     *
     * @return array{queued: int, skipped: int, failed: int}
     */
    public function queue(Realm $realm): array
    {
        $counts = ['queued' => 0, 'skipped' => 0, 'failed' => 0];

        $realm->notes()
            ->whereIn('origin', [NoteOrigin::Capture->value, NoteOrigin::Import->value])
            ->whereNull('withdrawn_at')
            ->orderBy('id')
            ->each(function (Note $note) use (&$counts) {
                if ($this->hasOpenWork($note)) {
                    $counts['skipped']++;

                    return;
                }

                $failedIds = Extraction::query()->where('note_id', $note->id)->where('status', ExtractionStatus::Failed->value)->pluck('id');

                try {
                    $this->extractor->queue($note);
                    $counts['queued']++;
                } catch (Throwable $failure) {
                    report($failure);
                    $counts['failed']++;
                } finally {
                    Extraction::query()->whereIn('id', $failedIds)->where('status', ExtractionStatus::Failed->value)->update(['status' => ExtractionStatus::Superseded->value]);
                }
            });

        return $counts;
    }

    /**
     * Whether the note has a queued, running or proposed extraction that re-extraction must not duplicate.
     */
    private function hasOpenWork(Note $note): bool
    {
        return Extraction::query()->where('note_id', $note->id)->whereIn('status', [
            ExtractionStatus::Queued->value,
            ExtractionStatus::Running->value,
            ExtractionStatus::Proposed->value,
        ])->exists();
    }
}
