<?php

namespace App\Http\Controllers\Review;

use App\Extraction\ExtractableTypes;
use App\Extraction\ExtractionReview;
use App\Extraction\ExtractionStatus;
use App\Extraction\ReviewDecisionRefused;
use App\Graph\Ontology;
use App\Http\Controllers\Controller;
use App\Models\Extraction;
use App\Permissions\PermissionFilter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * One extraction for review: the note, its proposed nodes and edges, the dropped items and "Approve all".
 */
class ExtractionController extends Controller
{
    /**
     * @param ExtractionReview $review records the decisions
     * @param ExtractableTypes $types the labels and relationship types a reviewer may edit an item to
     * @param Ontology $ontology the only reader of the ontology config
     * @param PermissionFilter $permissions the one rule for which notes a user may see
     */
    public function __construct(
        private readonly ExtractionReview $review,
        private readonly ExtractableTypes $types,
        private readonly Ontology $ontology,
        private readonly PermissionFilter $permissions,
    ) {
    }

    /**
     * Show the note with its items, the report and, while the extraction is open, the decision forms.
     *
     * @throws AuthorizationException when the user may not review the extraction
     */
    public function show(Request $request, Extraction $extraction): View
    {
        Gate::forUser($request->user())->authorize('view', $extraction);

        if (! $this->permissions->notes($request->user(), $extraction->realm)->whereKey($extraction->note_id)->exists()) {
            throw new AuthorizationException('You may not see this note.');
        }

        $items = $extraction->items()->orderBy('id')->get();
        $nodes = $items->where('kind', 'node')->values();

        return view('review.show', [
            'extraction' => $extraction->load('note.author'),
            'open' => $extraction->status === ExtractionStatus::Proposed,
            'nodes' => $nodes,
            'edges' => $items->where('kind', 'edge')->values(),
            'closures' => $items->where('kind', 'closure')->values(),
            'names' => $nodes->mapWithKeys(fn ($node) => [$node->key => ($node->edited ?? $node->proposal)['label'].' '.$this->nameOf($node->edited ?? $node->proposal)]),
            'dropped' => $extraction->report['dropped'] ?? [],
            'labels' => $this->types->labels(),
            'relationshipTypes' => $this->types->relationshipTypes(),
            'properties' => collect($this->types->labels())->mapWithKeys(fn (string $label) => [$label => $this->ontology->properties($label)])->all(),
        ]);
    }

    /**
     * Approve every proposed item of the extraction, nodes first.
     *
     * @throws AuthorizationException when the user may not review the extraction
     */
    public function approveAll(Request $request, Extraction $extraction): RedirectResponse
    {
        try {
            $count = $this->review->approveAll($request->user(), $extraction);
        } catch (ReviewDecisionRefused $refused) {
            return redirect()->route('review.show', $extraction)->withErrors(['review' => $refused->getMessage()]);
        }

        return redirect()->route('review.show', $extraction)->with('status', trans_choice(':count item approved.|:count items approved.', $count));
    }

    /**
     * The naming property value of a proposed node; a node waiting for a label that is not in the ontology yet uses `name`, the naming property every approved new label gets.
     *
     * @param array{label: string, properties: array<string, mixed>} $node
     */
    private function nameOf(array $node): string
    {
        $naming = in_array($node['label'], $this->ontology->labels(), true) ? $this->ontology->namingProperty($node['label']) : 'name';

        return (string) ($node['properties'][$naming] ?? '');
    }
}
