<?php

namespace App\Imports;

use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Models\ImportBatch;
use Generator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Queued job that writes every proposed row of an approved batch, with its decisions applied, through the graph write path in one transaction;
 * a failure leaves nothing in the graph and marks the batch failed.
 */
class WriteImportBatch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param int $batchId the approved batch to write
     * @param int $chunkSize rows read and counted as processed per step
     */
    public function __construct(
        public readonly int $batchId,
        public readonly int $chunkSize = 500,
    ) {
        $this->afterCommit();
    }

    /**
     * Write the batch when it is being written, after removing what an earlier attempt left in the graph, then mark its proposed rows written and the batch done.
     */
    public function handle(GraphWriter $writer, ImportRowWrites $rowWrites, ImportGraphRemoval $removal): void
    {
        $batch = ImportBatch::query()->find($this->batchId);

        if ($batch?->status !== ImportBatchStatus::Writing) {
            return;
        }

        $removal->remove($batch);
        $writer->writeAll($this->writes($batch, $rowWrites));

        DB::transaction(function () use ($batch): void {
            $batch->rows()->where('status', ImportRowStatus::Proposed->value)->update(['status' => ImportRowStatus::Written->value]);
            $batch->update(['status' => ImportBatchStatus::Done, 'processed_rows' => $batch->total_rows]);
        });
    }

    /**
     * The graph writes of the batch's proposed rows in row order, counting processed rows per chunk as they are handed out.
     *
     * @return Generator<int, GraphWrite>
     */
    private function writes(ImportBatch $batch, ImportRowWrites $rowWrites): Generator
    {
        $processed = 0;
        $batch->update(['processed_rows' => 0]);

        foreach ($batch->rows()->orderBy('row_number')->lazyById($this->chunkSize) as $row) {
            if ($row->status === ImportRowStatus::Proposed) {
                $write = $rowWrites->forRow($batch, $row);

                if ($write !== null) {
                    yield $write;
                }
            }

            if (++$processed % $this->chunkSize === 0) {
                $batch->update(['processed_rows' => $processed]);
            }
        }
    }

    /**
     * Mark the batch failed with the error, then take whatever of it reached the graph out again; a removal that fails is reported, not thrown.
     */
    public function failed(Throwable $failure): void
    {
        ImportBatch::query()->whereKey($this->batchId)->update([
            'status' => ImportBatchStatus::Failed->value,
            'error' => $failure->getMessage(),
        ]);

        $batch = ImportBatch::query()->find($this->batchId);

        if ($batch === null) {
            return;
        }

        try {
            app(ImportGraphRemoval::class)->remove($batch);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
