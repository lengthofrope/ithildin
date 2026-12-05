<?php

namespace App\Extraction;

use App\Models\Note;
use App\Models\Realm;
use App\Notes\NoteOrigin;
use Throwable;

/**
 * Queues a new extraction for the notes of a realm that went through extraction: captured and imported notes that are not withdrawn.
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
     * Queue one extraction per note; a failing dispatch is reported, leaves that extraction failed and does not stop the others.
     *
     * @return array{queued: int, failed: int}
     */
    public function queue(Realm $realm): array
    {
        $counts = ['queued' => 0, 'failed' => 0];

        $realm->notes()
            ->whereIn('origin', [NoteOrigin::Capture->value, NoteOrigin::Import->value])
            ->whereNull('withdrawn_at')
            ->orderBy('id')
            ->each(function (Note $note) use (&$counts) {
                try {
                    $this->extractor->queue($note);
                    $counts['queued']++;
                } catch (Throwable $failure) {
                    report($failure);
                    $counts['failed']++;
                }
            });

        return $counts;
    }
}
