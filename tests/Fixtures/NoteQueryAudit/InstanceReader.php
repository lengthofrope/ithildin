<?php

namespace Tests\Fixtures\NoteQueryAudit;

use App\Models\Note;

/**
 * Fixture: reads notes through a new model instance instead of a static call, which the audit must report.
 */
class InstanceReader
{
    /**
     * Every note, filter bypassed.
     */
    public function all(): mixed
    {
        return (new Note())->newQuery()->get();
    }
}
