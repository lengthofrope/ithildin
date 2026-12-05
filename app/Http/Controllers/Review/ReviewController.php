<?php

namespace App\Http\Controllers\Review;

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionMetrics;
use App\Extraction\ExtractionRequeue;
use App\Extraction\ReviewDecisionRefused;
use App\Extraction\ReviewQueue;
use App\Models\Extraction;
use App\Http\Controllers\Controller;
use App\Realms\ActiveRealmResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The review queue: the notes with open proposals in the active realm and the failed extractions that can be re-queued.
 */
class ReviewController extends Controller
{
    /**
     * @param ActiveRealmResolver $resolver resolves the realm the user is working in
     * @param ReviewQueue $queue the extractions the user may review
     * @param ExtractionRequeue $requeue runs a failed extraction again
     * @param ExtractionMetrics $metrics the figures over the last reviewed notes
     */
    public function __construct(
        private readonly ActiveRealmResolver $resolver,
        private readonly ReviewQueue $queue,
        private readonly ExtractionRequeue $requeue,
        private readonly ExtractionMetrics $metrics,
    ) {
    }

    /**
     * Show the open extractions newest first, then the failed ones.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $realm = $this->resolver->resolve($user);

        return view('review.index', [
            'realm' => $realm,
            'metrics' => $realm === null ? null : $this->metrics->forRealm($user, $realm),
            'open' => $realm === null ? collect() : $this->queue->extractions($user, $realm)->with('note.author')->withCount(['items as open_items_count' => fn ($items) => $items->whereIn('status', [ExtractionItemStatus::Proposed->value, ExtractionItemStatus::WaitingType->value])])->latest('id')->get(),
            'failed' => $realm === null ? collect() : $this->queue->failed($user, $realm)->with('note.author')->latest('id')->get(),
        ]);
    }

    /**
     * Queue a new extraction for the note of a failed one.
     *
     * @throws AuthorizationException when the user may not review the extraction
     */
    public function requeue(Request $request, Extraction $extraction): RedirectResponse
    {
        try {
            $this->requeue->requeue($request->user(), $extraction);
        } catch (ReviewDecisionRefused $refused) {
            return redirect()->route('review.index')->withErrors(['review' => $refused->getMessage()]);
        }

        return redirect()->route('review.index')->with('status', __('The note is queued for extraction again.'));
    }
}
