<?php

namespace Tests\Fixtures\NoteQueryAudit;

/**
 * Fixture: mentions Note::query() only in this comment and never queries notes, so the audit must not report it.
 */
class FilteredReader
{
    /**
     * A harmless value.
     */
    public function label(): string
    {
        return 'no query here';
    }
}
