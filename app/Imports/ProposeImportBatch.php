<?php

namespace App\Imports;

use App\Models\ImportBatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Queued job that proposes every row of an uploaded batch with the given mapping and leaves the batch in review; a failure marks it failed.
 */
class ProposeImportBatch implements ShouldQueue
{
    use Queueable;

    private const PROPOSABLE = [ImportBatchStatus::Uploaded, ImportBatchStatus::Proposing, ImportBatchStatus::Review, ImportBatchStatus::Failed];

    public int $tries = 1;

    /**
     * @param int $batchId the batch to propose
     * @param array<string, mixed> $mapping the mapping array, validated when the job runs
     */
    public function __construct(
        public readonly int $batchId,
        public readonly array $mapping,
    ) {
        $this->afterCommit();
    }

    /**
     * Propose the batch; a batch that is being written, done or undone is left alone.
     */
    public function handle(ImportProposer $proposer): void
    {
        $batch = ImportBatch::query()->findOrFail($this->batchId);

        if (! in_array($batch->status, self::PROPOSABLE, true)) {
            return;
        }

        $batch->update(['status' => ImportBatchStatus::Proposing, 'error' => null, 'counts' => null, 'processed_rows' => 0]);
        $proposer->propose($batch, ImportMapping::fromArray($this->mapping));
        $batch->update(['status' => ImportBatchStatus::Review]);
    }

    /**
     * Mark the batch failed with the error.
     */
    public function failed(Throwable $failure): void
    {
        ImportBatch::query()->whereKey($this->batchId)->update([
            'status' => ImportBatchStatus::Failed->value,
            'error' => $failure->getMessage(),
        ]);
    }
}
