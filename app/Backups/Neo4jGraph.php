<?php

namespace App\Backups;

use App\Graph\Neo4jConnection;
use Throwable;

/**
 * Exports and replays the Neo4j database as Cypher through APOC's streamed export (ADR-003).
 */
final class Neo4jGraph
{
    private const EXPORT_QUERY = "CALL apoc.export.cypher.all(null, {stream: true, format: 'plain'}) YIELD cypherStatements RETURN cypherStatements";

    /**
     * @param Neo4jConnection $connection The app's Neo4j client binding.
     */
    public function __construct(private readonly Neo4jConnection $connection)
    {
    }

    /**
     * Writes every statement needed to rebuild the database to the stream.
     *
     * @param resource $out Writable stream.
     *
     * @throws BackupException When Neo4j cannot be reached or the export fails.
     */
    public function export($out): void
    {
        try {
            foreach ($this->connection->client()->run(self::EXPORT_QUERY) as $row) {
                fwrite($out, (string) $row->get('cypherStatements'));
            }
        } catch (Throwable $exception) {
            throw new BackupException('The Neo4j export failed: '.$exception->getMessage(), 0, $exception);
        }
    }
}
