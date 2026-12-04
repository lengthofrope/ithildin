<?php

namespace App\Console\Commands;

use App\Backups\BackupException;
use App\Backups\RestoreService;
use Illuminate\Console\Command;

/**
 * Restores an encrypted backup into empty PostgreSQL and Neo4j databases.
 */
class RestoreCommand extends Command
{
    protected $signature = 'ithildin:restore {timestamp : The backup timestamp, e.g. 20261204-030000} {--force : Replace the contents of non-empty databases}';

    protected $description = 'Restore an encrypted backup into empty PostgreSQL and Neo4j databases';

    /**
     * Restore the named backup and report the outcome.
     */
    public function handle(RestoreService $restores): int
    {
        try {
            $restores->restore((string) $this->argument('timestamp'), (bool) $this->option('force'));
        } catch (BackupException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Backup restored: '.$this->argument('timestamp'));

        return self::SUCCESS;
    }
}
