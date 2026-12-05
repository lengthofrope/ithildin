<?php

namespace App\Imports;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queued job that writes every proposed row of an approved batch, with its decisions applied, through the graph write path.
 */
class WriteImportBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param int $batchId the approved batch to write
     */
    public function __construct(
        public readonly int $batchId,
    ) {
        $this->afterCommit();
    }

    /**
     * Write the batch.
     */
    public function handle(): void
    {
    }
}
