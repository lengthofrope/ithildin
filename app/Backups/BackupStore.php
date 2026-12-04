<?php

namespace App\Backups;

use Illuminate\Contracts\Filesystem\Filesystem;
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
     * @throws BackupException When encrypting or writing fails.
     */
    public function writeEncrypted(BackupCipher $cipher, array $sources): void
    {
        $disk = $this->disk();
        $written = [];

        try {
            foreach ($sources as $name => $stream) {
                $partial = $name.'.partial';
                $written[] = $partial;
                $target = fopen('php://temp', 'w+b');
                $cipher->encrypt($stream, $target);
                rewind($target);
                $disk->writeStream($partial, $target);
                fclose($target);
            }

            foreach (array_keys($sources) as $name) {
                $disk->move($name.'.partial', $name);
            }
        } catch (Throwable $exception) {
            foreach ([...$written, ...array_keys($sources)] as $file) {
                $disk->delete($file);
            }

            throw $exception instanceof BackupException ? $exception : new BackupException('Writing the backup failed: '.$exception->getMessage(), 0, $exception);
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
