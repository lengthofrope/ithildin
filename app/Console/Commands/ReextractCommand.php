<?php

namespace App\Console\Commands;

use App\Extraction\Reextraction;
use App\Models\Realm;
use Illuminate\Console\Command;

/**
 * Queues a new extraction for every captured and imported note of a realm.
 */
class ReextractCommand extends Command
{
    protected $signature = 'ithildin:reextract {realm : The realm id}';

    protected $description = 'Queue a new extraction for every not withdrawn capture and import note of a realm';

    /**
     * Queue the extractions and print how many were queued, skipped and failed; a failed dispatch makes the command fail.
     */
    public function handle(Reextraction $reextraction): int
    {
        $realmArgument = (string) $this->argument('realm');
        $realm = ctype_digit($realmArgument) ? Realm::query()->find((int) $realmArgument) : null;

        if ($realm === null) {
            $this->error("Realm {$realmArgument} does not exist.");

            return self::FAILURE;
        }

        $counts = $reextraction->queue($realm);
        $this->line("{$realm->name}: {$counts['queued']} queued, {$counts['skipped']} skipped, {$counts['failed']} failed");

        return $counts['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
