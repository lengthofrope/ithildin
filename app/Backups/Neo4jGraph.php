<?php

namespace App\Backups;

use App\Graph\Neo4jConnection;
use Throwable;

/**
 * Exports and replays the Neo4j database as Cypher through APOC's streamed export (ADR-003).
 */
final class Neo4jGraph
{
    private const CONSTRAINTS_QUERY = 'SHOW CONSTRAINTS YIELD name';

    private const INDEXES_QUERY = "SHOW INDEXES YIELD name, type WHERE type <> 'LOOKUP'";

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
                $statements = (string) $row->get('cypherStatements');

                if (fwrite($out, $statements) !== strlen($statements)) {
                    throw new BackupException('Writing the Neo4j export to the temporary buffer failed.');
                }
            }
        } catch (Throwable $exception) {
            throw new BackupException('The Neo4j export failed: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Tells whether the database holds no nodes and no user constraints or non-lookup indexes,
     * the same set that wipe() removes.
     *
     * @throws BackupException When Neo4j cannot be reached.
     */
    public function isEmpty(): bool
    {
        try {
            $client = $this->connection->client();

            return $client->run('MATCH (n) RETURN count(n) AS count')->first()->get('count') === 0
                && count($client->run(self::CONSTRAINTS_QUERY)) === 0
                && count($client->run(self::INDEXES_QUERY)) === 0;
        } catch (Throwable $exception) {
            throw new BackupException('Neo4j cannot be reached: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Removes all nodes, relationships, constraints and indexes.
     *
     * @throws BackupException When Neo4j cannot be reached.
     */
    public function wipe(): void
    {
        try {
            $client = $this->connection->client();
            $client->run('MATCH (n) CALL { WITH n DETACH DELETE n } IN TRANSACTIONS OF 10000 ROWS');

            foreach ($client->run(self::CONSTRAINTS_QUERY) as $row) {
                $client->run('DROP CONSTRAINT '.$this->quote($row->get('name')));
            }

            foreach ($client->run(self::INDEXES_QUERY) as $row) {
                $client->run('DROP INDEX '.$this->quote($row->get('name')));
            }
        } catch (Throwable $exception) {
            throw new BackupException('Clearing Neo4j failed: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Replays exported Cypher statements one by one.
     *
     * @param resource $in Readable stream holding the export.
     *
     * @throws BackupException When a statement fails.
     */
    public function import($in): void
    {
        $statements = preg_split('/;\R/', (string) stream_get_contents($in), -1, PREG_SPLIT_NO_EMPTY);

        try {
            foreach ($statements as $statement) {
                if (trim($statement) !== '') {
                    $this->connection->client()->run(trim($statement));
                }
            }
        } catch (Throwable $exception) {
            throw new BackupException('Replaying the Neo4j export failed: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Quotes a schema object name for use in Cypher.
     */
    private function quote(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }
}
