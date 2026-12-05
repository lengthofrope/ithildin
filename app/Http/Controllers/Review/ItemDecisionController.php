<?php

namespace App\Http\Controllers\Review;

use App\Extraction\ExtractionReview;
use App\Extraction\ReviewDecisionRefused;
use App\Http\Controllers\Controller;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The decisions on one proposed item: approve, edit, link to the suggested match and reject; a refusal is shown next to the item.
 */
class ItemDecisionController extends Controller
{
    /**
     * @param ExtractionReview $review records the decisions
     */
    public function __construct(private readonly ExtractionReview $review)
    {
    }

    /**
     * Approve the item as proposed.
     */
    public function approve(Request $request, Extraction $extraction, ExtractionItem $item): RedirectResponse
    {
        return $this->decide($extraction, $item, fn () => $this->review->approve($request->user(), $item));
    }

    /**
     * Edit the item and approve the edited version.
     */
    public function edit(Request $request, Extraction $extraction, ExtractionItem $item): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['sometimes', 'string'],
            'properties' => ['sometimes', 'array'],
            'properties.*' => ['nullable', 'string'],
            'type' => ['sometimes', 'string'],
            'valid_from' => ['nullable', 'string'],
        ]);

        if (isset($data['properties'])) {
            $data['properties'] = array_filter(array_map(fn (?string $value) => trim((string) $value), $data['properties']), fn (string $value) => $value !== '');
        }

        if (array_key_exists('valid_from', $data)) {
            $data['valid_from'] = trim((string) $data['valid_from']) === '' ? null : trim($data['valid_from']);
        }

        return $this->decide($extraction, $item, fn () => $this->review->edit($request->user(), $item, $data));
    }

    /**
     * Link the node to its suggested existing node.
     */
    public function link(Request $request, Extraction $extraction, ExtractionItem $item): RedirectResponse
    {
        return $this->decide($extraction, $item, fn () => $this->review->link($request->user(), $item));
    }

    /**
     * Reject the item; nothing is written.
     */
    public function reject(Request $request, Extraction $extraction, ExtractionItem $item): RedirectResponse
    {
        return $this->decide($extraction, $item, fn () => $this->review->reject($request->user(), $item));
    }

    /**
     * Run the decision and go back to the extraction; a refusal comes back as an error of the item.
     *
     * @param callable(): void $decision
     */
    private function decide(Extraction $extraction, ExtractionItem $item, callable $decision): RedirectResponse
    {
        try {
            $decision();
        } catch (ReviewDecisionRefused $refused) {
            return redirect()->route('review.show', $extraction)->withErrors([$this->errorKey($item) => $refused->getMessage()])->withInput();
        }

        return redirect()->route('review.show', $extraction);
    }

    /**
     * The error bag key the view reads for the item.
     */
    private function errorKey(ExtractionItem $item): string
    {
        return 'item_'.$item->id;
    }
}
