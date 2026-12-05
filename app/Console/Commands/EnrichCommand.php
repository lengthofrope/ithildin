<?php

namespace App\Console\Commands;

use App\Enrichment\EnrichmentSettings;
use App\Enrichment\QueueEnrichment;
use App\Models\Realm;
use Illuminate\Console\Command;

/**
 * Queues the enrichment of every eligible entity of a realm, and with --retry the failed and skipped enrichments again.
 */
class EnrichCommand extends Command
{
    protected $signature = 'ithildin:enrich {realm : The realm id} {--retry : Also queue the failed and skipped enrichments of the realm again}';

    protected $description = 'Queue the enrichment of every work and artist with an external id in a realm';

    /**
     * Queue the enrichments and print how many were queued and re-queued; a missing realm or switched-off enrichment makes the command fail.
     */
    public function handle(QueueEnrichment $queue, EnrichmentSettings $settings): int
    {
        $realmArgument = (string) $this->argument('realm');
        $realm = ctype_digit($realmArgument) ? Realm::query()->find((int) $realmArgument) : null;

        if ($realm === null) {
            $this->error("Realm {$realmArgument} does not exist.");

            return self::FAILURE;
        }

        if (! $settings->isEnabled()) {
            $this->error('Enrichment is switched off; switch it on under Admin > Model providers first.');

            return self::FAILURE;
        }

        $queued = count($queue->queueAll($realm->id, null));
        $requeued = $this->option('retry') ? count($queue->retry($realm->id)) : 0;
        $this->line("{$realm->name}: {$queued} queued, {$requeued} re-queued");

        return self::SUCCESS;
    }
}
