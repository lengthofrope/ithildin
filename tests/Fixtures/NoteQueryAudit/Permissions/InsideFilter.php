<?php

namespace Tests\Fixtures\NoteQueryAudit\Permissions;

use App\Models\Note;

/**
 * Fixture: a note query inside the permissions directory, which the audit allows.
 */
class InsideFilter
{
    /**
     * All notes, as the filter itself may.
     */
    public function all(): mixed
    {
        return Note::query()->get();
    }
}
