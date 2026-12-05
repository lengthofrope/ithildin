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
 * The decisions on one proposed item: approve, edit, link to the suggested match or a picked node and reject; a refusal is shown next to the item.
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
            'properties.*' => ['nullable'],
            'properties.*.*' => ['nullable', 'string'],
            'type' => ['sometimes', 'string'],
            'valid_from' => ['nullable', 'string'],
        ]);

        if (isset($data['properties'])) {
            $data['properties'] = $this->cleanProperties($data['properties']);
        }

        if (array_key_exists('valid_from', $data)) {
            $data['valid_from'] = trim((string) $data['valid_from']) === '' ? null : trim($data['valid_from']);
        }

        return $this->decide($extraction, $item, fn () => $this->review->edit($request->user(), $item, $data));
    }

    /**
     * Trim the submitted values and drop the blank ones; a list input becomes a list of trimmed non-empty strings, never split on commas.
     *
     * @param array<string, string|list<string|null>|null> $submitted
     * @return array<string, string|list<string>>
     */
    private function cleanProperties(array $submitted): array
    {
        $clean = [];

        foreach ($submitted as $key => $value) {
            if (is_array($value)) {
                $items = array_values(array_filter(array_map(fn (mixed $item) => trim((string) $item), $value), fn (string $item) => $item !== ''));

                if ($items !== []) {
                    $clean[$key] = $items;
                }

                continue;
            }

            $value = trim((string) $value);

            if ($value !== '') {
                $clean[$key] = $key === 'aliases' ? [$value] : $value;
            }
        }

        return $clean;
    }

    /**
     * Link the node to the picked existing node, or to its suggested match when no picker was submitted; a submitted picker without a pick is refused.
     */
    public function link(Request $request, Extraction $extraction, ExtractionItem $item): RedirectResponse
    {
        $data = $request->validate(['node_id' => ['nullable', 'string', 'max:200']]);
        $nodeId = trim((string) ($data['node_id'] ?? ''));

        if ($request->exists('node_id') && $nodeId === '') {
            return redirect()->route('review.show', $extraction)->withErrors([$this->errorKey($item) => __('Pick a node to link to.')]);
        }

        return $this->decide($extraction, $item, fn () => $this->review->link($request->user(), $item, $nodeId === '' ? null : $nodeId));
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
