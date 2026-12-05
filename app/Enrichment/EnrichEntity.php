<?php

namespace App\Enrichment;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued job that runs one stored enrichment.
 */
class EnrichEntity implements ShouldQueue
{
    use Queueable;

    /**
     * @param int $enrichmentId the enrichments row to run
     */
    public function __construct(public readonly int $enrichmentId)
    {
        $this->onQueue('enrichment');
        $this->afterCommit();
    }

    /**
     * Run the enrichment.
     */
    public function handle(): void
    {
    }
}
