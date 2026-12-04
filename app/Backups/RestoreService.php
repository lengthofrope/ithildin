<?php

namespace App\Backups;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Restores one timestamped backup into empty PostgreSQL and Neo4j databases.
 */
final class RestoreService
{
    /**
     * @param PostgresDatabase $postgres PostgreSQL restore tool.
     * @param Neo4jGraph $neo4j Neo4j importer.
     */
    public function __construct(
        private readonly PostgresDatabase $postgres,
        private readonly Neo4jGraph $neo4j,
    ) {
    }

    /**
     * Decrypts both files first, so a wrong key or damaged file changes nothing, then restores both stores.
     *
     * @param string $timestamp The backup timestamp, as printed by ithildin:backup.
     * @param bool $force Replace the contents of non-empty databases instead of refusing.
     *
     * @throws BackupException When a file is missing or unreadable, a target is not empty or restoring fails.
     */
    public function restore(string $timestamp, bool $force): void
    {
        if (preg_match('/^\d{8}-\d{6}$/', $timestamp) !== 1) {
            throw new BackupException('Invalid backup timestamp: '.$timestamp.' (expected YYYYMMDD-HHMMSS).');
        }

        $cipher = new BackupCipher((string) config('ithildin.backups.key'));
        $dumpFile = tempnam(sys_get_temp_dir(), 'ithildin-pg-');
        $graph = fopen('php://temp', 'w+b');

        try {
            $dump = fopen($dumpFile, 'wb');

            try {
                $this->decryptTo($cipher, $timestamp.'-postgres.dump.enc', $dump);
            } finally {
                fclose($dump);
            }

            $this->decryptTo($cipher, $timestamp.'-neo4j.cypher.enc', $graph);
            rewind($graph);

            if (! $force && ! ($this->postgres->isEmpty() && $this->neo4j->isEmpty())) {
                throw new BackupException('A target database is not empty; use --force to replace its contents.');
            }

            if ($force) {
                $this->postgres->wipe();
                $this->neo4j->wipe();
            }

            $this->postgres->restore($dumpFile);
            $this->neo4j->import($graph);
        } finally {
            fclose($graph);
            @unlink($dumpFile);
        }
    }

    /**
     * Decrypts a stored backup file into the stream; the caller keeps ownership of the target stream.
     *
     * @param resource $target Writable stream.
     *
     * @throws BackupException When the file is missing or does not decrypt.
     */
    private function decryptTo(BackupCipher $cipher, string $name, $target): void
    {
        $disk = $this->disk();

        if (! $disk->exists($name)) {
            throw new BackupException('Backup file not found: '.$name);
        }

        $source = $disk->readStream($name);

        try {
            $cipher->decrypt($source, $target);
        } finally {
            fclose($source);
        }
    }

    /**
     * The backups disk.
     */
    private function disk(): Filesystem
    {
        return Storage::disk(config('ithildin.backups.disk'));
    }
}
