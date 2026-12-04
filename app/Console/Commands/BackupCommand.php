<?php

namespace App\Console\Commands;

use App\Backups\BackupException;
use App\Backups\BackupService;
use Illuminate\Console\Command;

/**
 * Writes an encrypted backup of PostgreSQL and Neo4j to the backups disk.
 */
class BackupCommand extends Command
{
    protected $signature = 'ithildin:backup';

    protected $description = 'Write an encrypted backup of PostgreSQL and Neo4j';

    /**
     * Create the backup and report its timestamp.
     */
    public function handle(BackupService $backups): int
    {
        try {
            $this->info('Backup written: '.$backups->create());
        } catch (BackupException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
