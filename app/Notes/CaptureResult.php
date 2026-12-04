<?php

namespace App\Notes;

use App\Models\Note;

/**
 * The outcome of a capture: the note and whether this call created it.
 */
final readonly class CaptureResult
{
    /**
     * @param Note $note the new note, or the existing one for a replayed client id
     * @param bool $created whether this call inserted the note
     */
    public function __construct(public Note $note, public bool $created)
    {
    }
}
