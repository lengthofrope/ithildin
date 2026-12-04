<?php

namespace App\Backups;

use Illuminate\Support\Carbon;

/**
 * Creates one timestamped, encrypted backup of PostgreSQL and Neo4j.
 */
final class BackupService
{
    /**
     * @param PostgresDatabase $postgres PostgreSQL dump tool.
     * @param Neo4jGraph $neo4j Neo4j exporter.
     * @param BackupStore $store Backups disk writer.
     */
    public function __construct(
        private readonly PostgresDatabase $postgres,
        private readonly Neo4jGraph $neo4j,
        private readonly BackupStore $store,
    ) {
    }

    /**
     * Dumps both databases and writes them encrypted; nothing is written when either dump fails.
     *
     * @return string The timestamp that names the backup.
     *
     * @throws BackupException When the key is invalid, a dump fails or writing fails.
     */
    public function create(): string
    {
        $cipher = new BackupCipher((string) config('ithildin.backups.key'));
        $timestamp = Carbon::now()->format(BackupStore::TIMESTAMP_FORMAT);
        $graph = fopen('php://temp', 'w+b');
        $dump = fopen('php://temp', 'w+b');

        try {
            $this->neo4j->export($graph);
            $this->postgres->dump($dump);
            rewind($graph);
            rewind($dump);

            $this->store->writeEncrypted($cipher, [
                $timestamp.'-postgres.dump.enc' => $dump,
                $timestamp.'-neo4j.cypher.enc' => $graph,
            ]);
        } finally {
            fclose($graph);
            fclose($dump);
        }

        $this->store->prune();

        return $timestamp;
    }
}
