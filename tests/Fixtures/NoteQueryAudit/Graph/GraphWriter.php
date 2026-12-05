<?php

namespace Tests\Fixtures\NoteQueryAudit\Graph;

/**
 * Fixture: matches a Note node only to write MENTIONED_IN, at the path of the known graph write path.
 */
class GraphWriter
{
    public const QUERY = 'MATCH (entity {id: $id}) MERGE (note:Note {id: $noteId}) MERGE (entity)-[:MENTIONED_IN]->(note)';
}
