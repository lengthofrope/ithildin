<?php

namespace App\Imports;

use App\Graph\Neo4jConnection;
use App\Models\ImportBatch;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Takes a written batch out of the graph again: its edges, then the nodes it created that nothing else holds on to.
 */
class ImportUndo
{
    /**
     * @param RealmAccess $access the rule for who may manage which realm
     * @param Neo4jConnection $connection the app's Neo4j client binding
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly Neo4jConnection $connection,
    ) {
    }

    /**
     * Delete the batch's edges and then the nodes created by the batch that have no edges left, in one transaction, and mark the batch and its written rows undone.
     *
     * @throws AuthorizationException when the user is neither a realm admin of the batch's realm nor a global admin
     * @throws ImportReviewRefused when the batch is not done
     */
    public function undo(User $user, ImportBatch $batch): void
    {
        if (! $this->access->mayManageMembers($user, $batch->realm)) {
            throw new AuthorizationException('Only realm admins and global admins may undo an import.');
        }

        if ($batch->status !== ImportBatchStatus::Done) {
            throw new ImportReviewRefused("Batch {$batch->id} is {$batch->status->value}; only a done batch can be undone.");
        }

        $this->removeFromGraph($batch);

        DB::transaction(function () use ($batch): void {
            $batch->rows()->where('status', ImportRowStatus::Written->value)->update(['status' => ImportRowStatus::Undone->value]);
            $batch->update(['status' => ImportBatchStatus::Undone]);
        });
    }

    /**
     * Delete the batch's edges, then sweep the realm's edgeless nodes created by this batch or by a batch of the realm that is undone or failed, all or nothing.
     */
    private function removeFromGraph(ImportBatch $batch): void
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
