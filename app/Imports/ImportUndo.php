<?php

namespace App\Imports;

use App\Models\ImportBatch;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Takes a written batch out of the graph again: its edges, then the nodes it created that nothing else holds on to.
 */
class ImportUndo
{
    /**
     * @param RealmAccess $access the rule for who may manage which realm
     * @param ImportGraphRemoval $removal takes the batch out of the graph
     */
    public function __construct(
        private readonly RealmAccess $access,
        private readonly ImportGraphRemoval $removal,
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

        $this->removal->remove($batch);

        DB::transaction(function () use ($batch): void {
            $batch->rows()->where('status', ImportRowStatus::Written->value)->update(['status' => ImportRowStatus::Undone->value]);
            $batch->update(['status' => ImportBatchStatus::Undone]);
        });
    }
}
