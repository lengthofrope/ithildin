<?php

namespace Tests\Fixtures\NoteQueryAudit\Graph;

/**
 * Fixture: reads Note nodes in Cypher without the filter next to the graph writer, which the audit must report.
 */
class NoteNodeReader
{
    public const QUERY = 'MATCH (note:Note) RETURN note.text';
}
