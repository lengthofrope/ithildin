<?php

namespace Tests\Fixtures\NoteQueryAudit;

/**
 * Fixture: reads note chunks in Cypher without the filter, which the audit must report.
 */
class CypherLeak
{
    public const QUERY = 'MATCH (chunk:NoteChunk) RETURN chunk.note_id';
}
