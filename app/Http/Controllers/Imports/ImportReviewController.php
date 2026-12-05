<?php

namespace App\Http\Controllers\Imports;

use App\Http\Controllers\Controller;
use App\Imports\ImportBatchStatus;
use App\Imports\ImportDecision;
use App\Imports\ImportReview;
use App\Imports\ImportReviewItems;
use App\Imports\ImportReviewRefused;
use App\Realms\ActiveRealmResolver;
use App\Realms\RealmAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The review page of a proposed batch, the decisions on its items and its approval.
 */
class ImportReviewController extends Controller
{
    use ResolvesImportBatch;

    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param RealmAccess $access the rule for who may manage which realm
     * @param ImportReview $review records decisions and approves
     * @param ImportReviewItems $items lists what there is to decide
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly RealmAccess $access,
        private readonly ImportReview $review,
        private readonly ImportReviewItems $items,
    ) {
    }

    /**
     * Show the summary and, for realm admins and global admins, the items to decide and the approval.
     */
    public function show(Request $request, int $batch): View
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);
        $mayReview = $this->access->mayManageMembers($request->user(), $batch->realm);
        $items = $mayReview && $batch->counts !== null ? $this->items->forBatch($batch) : ['conflicts' => [], 'checks' => []];
        $reviewable = $batch->status === ImportBatchStatus::Review || ($batch->status === ImportBatchStatus::Failed && $batch->counts !== null);

        return view('imports.review', [
            'batch' => $batch,
            'mayReview' => $mayReview && $reviewable,
            'conflicts' => $items['conflicts'],
            'checks' => $items['checks'],
            'undecided' => count(array_filter($items['conflicts'], fn (array $item) => $item['decision'] === null)),
        ]);
    }

    /**
     * Record the decision for one item.
     *
     * @throws AuthorizationException when the user may not review the batch
     */
    public function decide(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);
        $data = $request->validate([
            'item' => ['required', 'string'],
            'action' => ['required', Rule::in([ImportDecision::PICK, ImportDecision::KEEP_BOTH, ImportDecision::ACCEPT, ImportDecision::REJECT])],
            'candidate' => ['nullable', 'string'],
        ]);
        $decision = $data['action'] === ImportDecision::PICK ? ImportDecision::pick((string) ($data['candidate'] ?? '')) : ImportDecision::fromArray(['action' => $data['action']]);

        return $this->refusable($batch->id, fn () => $this->review->decide($request->user(), $batch, $data['item'], $decision), __('Decision saved.'));
    }

    /**
     * Approve the batch and queue its write.
     *
     * @throws AuthorizationException when the user may not review the batch
     */
    public function approve(Request $request, int $batch): RedirectResponse
    {
        $batch = $this->visibleBatch($request, $this->resolver, $batch);

        try {
            $this->review->approve($request->user(), $batch);
        } catch (ImportReviewRefused $refused) {
            return redirect()->route('imports.review', $batch)->withErrors(['review' => $refused->getMessage()]);
        }

        return redirect()->route('imports.show', $batch)->with('status', __('Import approved; writing to the graph.'))->with('queued', true);
    }

    /**
     * Run the action and go back to the review with its status, or with the refusal.
     */
    private function refusable(int $batchId, callable $action, string $status): RedirectResponse
    {
        try {
            $action();
        } catch (ImportReviewRefused $refused) {
            return redirect()->route('imports.review', $batchId)->withErrors(['review' => $refused->getMessage()]);
        }

        return redirect()->route('imports.review', $batchId)->with('status', $status);
    }
}
