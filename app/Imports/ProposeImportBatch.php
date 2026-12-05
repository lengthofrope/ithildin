<?php

namespace App\Imports;

use App\Models\ImportBatch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queued job that proposes every row of an uploaded batch with the given mapping and leaves the batch in review; a failure marks it failed.
 */
class ProposeImportBatch implements ShouldQueue
{
    use Queueable;

    private const PROPOSABLE = [ImportBatchStatus::Uploaded, ImportBatchStatus::Review, ImportBatchStatus::Failed];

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
     * Claim and propose the batch; a batch that is already proposing, being written, done or undone is left alone.
     */
    public function handle(ImportProposer $proposer): void
    {
        if (! $this->claim()) {
            return;
        }

        $batch = ImportBatch::query()->findOrFail($this->batchId);
        $mapping = ImportMapping::fromArray($this->mapping);
        $batch->update(['mapping' => $mapping->toArray()]);
        $proposer->propose($batch, $mapping);
        $batch->update(['status' => ImportBatchStatus::Review]);
    }

    /**
     * Move the batch to proposing in one conditional update, resetting its error, counts and processed rows and counting the run; false when it was not proposable.
     */
    private function claim(): bool
    {
        return ImportBatch::query()
            ->whereKey($this->batchId)
            ->whereIn('status', array_map(fn (ImportBatchStatus $status) => $status->value, self::PROPOSABLE))
            ->update(['status' => ImportBatchStatus::Proposing->value, 'error' => null, 'counts' => null, 'processed_rows' => 0, 'proposal_run' => DB::raw('proposal_run + 1')]) === 1;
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
