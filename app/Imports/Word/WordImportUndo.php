<?php

namespace App\Imports\Word;

use App\Extraction\ExtractionStatus;
use App\Graph\Neo4jConnection;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportReviewRefused;
use App\Imports\ImportRowStatus;
use App\Models\Extraction;
use App\Models\ImportBatch;
use App\Models\Note;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Takes a Word batch out of the realm: withdraws its notes, removes their nodes and facts from the graph and supersedes their open extractions. The only code that sets `withdrawn_at`.
 */
class WordImportUndo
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
     * Withdraw the batch's notes and supersede their open extractions in one transaction, delete their graph nodes and facts in one Neo4j transaction, then mark the rows and the batch undone; a failed graph step leaves the batch done so the undo can be repeated.
     *
     * The ordering matters: the withdrawal commits before the graph delete starts, and `NoteEmbedder::embed()` re-reads each note under a share lock before it writes, so an embed racing this undo either commits before the delete and is removed by it, or sees the withdrawal and writes nothing.
     *
     * @throws AuthorizationException when the user is neither a realm admin of the batch's realm nor a global admin
     * @throws ImportReviewRefused when the batch is not a done word batch
     */
    public function undo(User $user, ImportBatch $batch): void
    {
        if (! $this->access->mayManageMembers($user, $batch->realm)) {
            throw new AuthorizationException('Only realm admins and global admins may undo an import.');
        }

        if ($batch->kind !== WordImport::KIND || $batch->status !== ImportBatchStatus::Done) {
            throw new ImportReviewRefused("Batch {$batch->id} is not a done Word batch.");
        }

        $noteIds = $this->noteIds($batch);

        DB::transaction(function () use ($batch, $noteIds): void {
            Note::query()->where('import_batch_id', $batch->id)->where('realm_id', $batch->realm_id)->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);
            Extraction::query()
                ->whereIn('note_id', $noteIds)
                ->whereIn('status', [ExtractionStatus::Queued->value, ExtractionStatus::Running->value, ExtractionStatus::Proposed->value])
                ->update(['status' => ExtractionStatus::Superseded->value]);
        });

        $this->removeFromGraph($batch->realm_id, $noteIds);

        DB::transaction(function () use ($batch): void {
            $batch->rows()->where('status', ImportRowStatus::Written->value)->update(['status' => ImportRowStatus::Undone->value]);
            $batch->update(['status' => ImportBatchStatus::Undone]);
        });
    }

    /**
     * The ids of the batch's notes in its realm, withdrawn ones included so a repeated undo still cleans the graph.
     *
     * @return list<string>
     */
    private function noteIds(ImportBatch $batch): array
    {
        return Note::query()->where('import_batch_id', $batch->id)->where('realm_id', $batch->realm_id)->pluck('id')->all();
    }

    /**
     * Delete the facts of the notes, their Note and NoteChunk nodes and the entities that no edge holds any more, in one Neo4j transaction.
     *
     * @param list<string> $noteIds
     */
    private function removeFromGraph(int $realmId, array $noteIds): void
    {
        $parameters = ['realmId' => $realmId, 'noteIds' => $noteIds];
        $tx = $this->connection->client()->beginTransaction();

        try {
            $touched = collect($tx->run(
                'MATCH (n {realm_id: $realmId})-[r]-() WHERE r.source_note_id IN $noteIds AND NOT n:Note AND NOT n:NoteChunk RETURN DISTINCT n.id AS id',
                $parameters,
            ))->map(fn ($row) => $row->get('id'))->all();

            $tx->run('MATCH ()-[r {realm_id: $realmId}]->() WHERE r.source_note_id IN $noteIds DELETE r', $parameters);
            $tx->run('MATCH (n {realm_id: $realmId}) WHERE (n:Note AND n.id IN $noteIds) OR (n:NoteChunk AND n.note_id IN $noteIds) DETACH DELETE n', $parameters);
            $tx->run('MATCH (n {realm_id: $realmId}) WHERE n.id IN $touched AND NOT (n)--() DELETE n', [...$parameters, 'touched' => $touched]);
            $tx->commit();
        } catch (Throwable $e) {
            if (! $tx->isFinished()) {
                $tx->rollback();
            }

            throw $e;
        }
    }
}
