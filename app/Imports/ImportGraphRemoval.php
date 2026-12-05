<?php

namespace App\Imports;

use App\Graph\Neo4jConnection;
use App\Models\ImportBatch;
use Throwable;

/**
 * Takes a batch out of the graph: its edges, then the edgeless nodes of its realm that a removed, undone or failed batch created.
 */
class ImportGraphRemoval
{
    /**
     * @param Neo4jConnection $connection the app's Neo4j client binding
     */
    public function __construct(
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * Delete the batch's edges, then sweep the realm's edgeless nodes created by this batch or by a batch of the realm that is undone or failed, in one Neo4j transaction.
     */
    public function remove(ImportBatch $batch): void
    {
        $parameters = [
            'batchId' => $batch->id,
            'realmId' => $batch->realm_id,
            'sweptBatchIds' => $this->sweptBatchIds($batch),
        ];
        $tx = $this->connection->client()->beginTransaction();

        try {
            $tx->run('MATCH ()-[r {import_batch_id: $batchId, realm_id: $realmId}]->() DELETE r', $parameters);
            $tx->run('MATCH (n {realm_id: $realmId}) WHERE n.created_by_batch IN $sweptBatchIds AND NOT (n)--() DELETE n', $parameters);
            $tx->commit();
        } catch (Throwable $e) {
            if (! $tx->isFinished()) {
                $tx->rollback();
            }

            throw $e;
        }
    }

    /**
     * The ids of the batches whose orphaned nodes the sweep removes: this batch and every undone or failed batch of its realm.
     *
     * @return list<int>
     */
    private function sweptBatchIds(ImportBatch $batch): array
    {
        return ImportBatch::query()
            ->where('realm_id', $batch->realm_id)
            ->whereIn('status', [ImportBatchStatus::Undone->value, ImportBatchStatus::Failed->value])
            ->pluck('id')
            ->push($batch->id)
            ->unique()
            ->values()
            ->all();
    }
}
