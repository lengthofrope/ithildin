<?php

namespace App\Backups;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Writes backup files to the backups disk so that a failed write never leaves a partial file behind.
 */
final class BackupStore
{
    public const TIMESTAMP_FORMAT = 'Ymd-His';

    /**
     * Encrypts each source stream into its target file; either all files appear or none does.
     *
     * @param array<string, resource> $sources File name => plaintext stream.
     *
     * @throws BackupException When a file with the same name exists, or encrypting or writing fails.
     */
    public function writeEncrypted(BackupCipher $cipher, array $sources): void
    {
        $disk = $this->disk();
        $written = [];
        $moved = [];

        foreach (array_keys($sources) as $name) {
            if ($disk->exists($name)) {
                throw new BackupException('A backup with this timestamp already exists: '.$name);
            }
        }

        try {
            foreach ($sources as $name => $stream) {
                $partial = $name.'.partial';
                $written[] = $partial;
                $target = fopen('php://temp', 'w+b');

                try {
                    $cipher->encrypt($stream, $target);
                    rewind($target);
                    $disk->writeStream($partial, $target);
                } finally {
                    fclose($target);
                }
            }

            foreach (array_keys($sources) as $name) {
                $disk->move($name.'.partial', $name);
                $moved[] = $name;
            }
        } catch (Throwable $exception) {
            foreach ([...$written, ...$moved] as $file) {
                $disk->delete($file);
            }

            throw $exception instanceof BackupException ? $exception : new BackupException('Writing the backup failed: '.$exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Deletes backup files older than the configured retention, judged by the timestamp in their name.
     */
    public function prune(): void
    {
        $limit = Carbon::now()->subDays((int) config('ithildin.backups.retention_days'))->format(self::TIMESTAMP_FORMAT);
        $disk = $this->disk();

        foreach ($disk->files() as $file) {
            if (preg_match('/^(\d{8}-\d{6})-(postgres\.dump|neo4j\.cypher)\.enc$/', $file, $match) && $match[1] < $limit) {
                $disk->delete($file);
            }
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
