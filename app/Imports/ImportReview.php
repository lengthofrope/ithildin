<?php

namespace App\Imports;

use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\User;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * The review of a proposed batch: decisions on its conflicts and checked new entities, and its approval.
 */
class ImportReview
{
    /**
     * @param RealmAccess $access the rule for who may manage which realm
     */
    public function __construct(
        private readonly RealmAccess $access,
    ) {
    }

    /**
     * Record the decision for a proposed item, given by its key, on every row of the batch that proposes it.
     *
     * @throws AuthorizationException when the user is neither a realm admin of the batch's realm nor a global admin
     * @throws ImportReviewRefused when the batch is not in review, it does not propose the item or the decision does not fit it
     */
    public function decide(User $user, ImportBatch $batch, string $item, ImportDecision $decision): void
    {
        $this->authorize($user, $batch);
        $this->assertReviewable($batch);

        $rows = $this->rowsProposing($batch, ['key' => $item])->get();
        $node = $rows->isEmpty() ? null : collect($rows->first()->proposal['nodes'])->firstWhere('key', $item);

        if ($node === null) {
            throw new ImportReviewRefused("The batch proposes no item {$item}.");
        }

        $this->assertFits($node, $decision);

        foreach ($rows as $row) {
            $row->update(['decision' => [...($row->decision ?? []), $item => $decision->toArray()]]);
        }
    }

    /**
     * Approve the reviewed batch: move it to writing and queue its write.
     *
     * @throws AuthorizationException when the user is neither a realm admin of the batch's realm nor a global admin
     * @throws ImportReviewRefused when the batch is not in review or a conflict is undecided
     */
    public function approve(User $user, ImportBatch $batch): void
    {
        $this->authorize($user, $batch);
        $this->assertReviewable($batch);

        $undecided = $this->undecidedConflicts($batch);

        if ($undecided !== []) {
            throw new ImportReviewRefused('Decide every conflict before approving: '.implode(', ', $undecided).'.');
        }

        $claimed = ImportBatch::query()
            ->whereKey($batch->id)
            ->where('status', $batch->status->value)
            ->update(['status' => ImportBatchStatus::Writing->value, 'error' => null, 'processed_rows' => 0]);

        if ($claimed !== 1) {
            throw new ImportReviewRefused("Batch {$batch->id} changed while it was being approved.");
        }

        $batch->refresh();
        WriteImportBatch::dispatch($batch->id);
    }

    /**
     * The keys of the conflicts the batch proposes that have no decision yet.
     *
     * @return list<string>
     */
    private function undecidedConflicts(ImportBatch $batch): array
    {
        $undecided = [];

        $this->rowsProposing($batch, ['match' => MatchStatus::Conflict->value])->chunk(500, function ($rows) use (&$undecided): void {
                foreach ($rows as $row) {
                    foreach ($row->proposal['nodes'] as $node) {
                        if ($node['match'] === MatchStatus::Conflict->value && ! isset($row->decision[$node['key']])) {
                            $undecided[$node['key']] = true;
                        }
                    }
                }
            });

        return array_keys($undecided);
    }

    /**
     * Refuse users who may not manage the batch's realm.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $user, ImportBatch $batch): void
    {
        if (! $this->access->mayManageMembers($user, $batch->realm)) {
            throw new AuthorizationException('Only realm admins and global admins may review an import.');
        }
    }

    /**
     * Refuse a batch that is not waiting for review: in review, or failed while being written.
     *
     * @throws ImportReviewRefused
     */
    private function assertReviewable(ImportBatch $batch): void
    {
        $writeFailed = $batch->status === ImportBatchStatus::Failed && $batch->counts !== null;

        if ($batch->status !== ImportBatchStatus::Review && ! $writeFailed) {
            throw new ImportReviewRefused("Batch {$batch->id} is {$batch->status->value}, not in review.");
        }
    }

    /**
     * The proposed rows of the batch, in row order, whose proposal holds a node with these field values.
     *
     * @param array<string, string> $fields
     * @return Builder<ImportRow>
     */
    private function rowsProposing(ImportBatch $batch, array $fields): Builder
    {
        return $batch->rows()->getQuery()
            ->where('status', ImportRowStatus::Proposed->value)
            ->whereRaw("(proposal::jsonb -> 'nodes') @> ?::jsonb", [json_encode([$fields], JSON_THROW_ON_ERROR)])
            ->orderBy('row_number');
    }

    /**
     * Refuse a decision that does not fit the proposed node: pick a listed candidate or keep both for a conflict, accept or reject for a checked new entity.
     *
     * @param array<string, mixed> $node
     *
     * @throws ImportReviewRefused
     */
    private function assertFits(array $node, ImportDecision $decision): void
    {
        $fits = match ($decision->action) {
            ImportDecision::PICK => $node['match'] === MatchStatus::Conflict->value
                && in_array($decision->candidate, array_column($node['candidates'], 'id'), true),
            ImportDecision::KEEP_BOTH => $node['match'] === MatchStatus::Conflict->value,
            default => $node['check'] === true,
        };

        if (! $fits) {
            throw new ImportReviewRefused("Decision {$decision->action} does not fit item {$node['key']}.");
        }
    }
}
