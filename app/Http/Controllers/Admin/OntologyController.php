<?php

namespace App\Http\Controllers\Admin;

use App\Extraction\OntologyGovernance;
use App\Extraction\OntologyTypeProposalStatus;
use App\Graph\Ontology;
use App\Graph\OntologyAdditionRefused;
use App\Http\Controllers\Controller;
use App\Models\ExtractionItem;
use App\Models\OntologyTypeProposal;
use App\Notes\NoteVisibility;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Global admins decide on the node labels and relationship types the model proposed.
 */
class OntologyController extends Controller
{
    /**
     * @param OntologyGovernance $governance adds approved types to the ontology and releases the waiting items
     * @param Ontology $ontology lists the labels a relationship may connect
     */
    public function __construct(
        private readonly OntologyGovernance $governance,
        private readonly Ontology $ontology,
    ) {
    }

    /**
     * List the open proposals with an example of where each came from.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $proposals = OntologyTypeProposal::query()
            ->with(['realm', 'extraction.note'])
            ->where('status', OntologyTypeProposalStatus::Proposed)
            ->orderBy('id')
            ->get()
            ->map(fn (OntologyTypeProposal $proposal) => ['proposal' => $proposal, ...$this->example($proposal)]);

        return view('admin.ontology.index', [
            'proposals' => $proposals,
            'labels' => array_values(array_diff($this->ontology->labels(), ['Note'])),
        ]);
    }

    /**
     * Add the type to the ontology with the admin's description and endpoints.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function approve(Request $request, OntologyTypeProposal $proposal): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'description' => ['required', 'string', 'max:500'],
            'from' => ['sometimes', 'array'],
            'from.*' => ['string'],
            'to' => ['sometimes', 'array'],
            'to.*' => ['string'],
        ]);

        try {
            $this->governance->approve($proposal, $request->user(), $data['description'], $data['from'] ?? [], $data['to'] ?? []);
        } catch (OntologyAdditionRefused $e) {
            return back()->withErrors(['proposal' => $e->getMessage()]);
        }

        return redirect()->route('admin.ontology.index')->with('status', 'type-approved');
    }

    /**
     * Refuse the type and drop the items that waited for it.
     *
     * @throws AuthorizationException when the user is not a global admin
     */
    public function reject(Request $request, OntologyTypeProposal $proposal): RedirectResponse
    {
        $this->authorizeAdmin($request);

        try {
            $this->governance->reject($proposal, $request->user());
        } catch (OntologyAdditionRefused $e) {
            return back()->withErrors(['proposal' => $e->getMessage()]);
        }

        return redirect()->route('admin.ontology.index')->with('status', 'type-rejected');
    }

    /**
     * Build the example of a proposal: the note text when it is shared, what was proposed from it, and the endpoints it suggests.
     *
     * @return array{noteText: string|null, examples: list<string>, from: list<string>, to: list<string>}
     */
    private function example(OntologyTypeProposal $proposal): array
    {
        $note = $proposal->extraction?->note;
        $items = ExtractionItem::query()->where('extraction_id', $proposal->extraction_id)->get();
        $nodes = $items->where('kind', 'node')->keyBy('key');
        $edges = $items->where('kind', 'edge')->filter(fn (ExtractionItem $item) => ($item->proposal['type'] ?? null) === $proposal->name);

        $examples = $proposal->kind === 'label'
            ? $nodes->filter(fn (ExtractionItem $node) => ($node->proposal['label'] ?? null) === $proposal->name)->map(fn (ExtractionItem $node) => $this->nodeName($node))->values()->all()
            : $edges->map(fn (ExtractionItem $edge) => $this->nodeName($nodes[$edge->proposal['from']] ?? null).' '.$proposal->name.' '.$this->nodeName($nodes[$edge->proposal['to']] ?? null))->values()->all();

        return [
            'noteText' => $note?->visibility === NoteVisibility::Shared ? $note->text : null,
            'examples' => $examples,
            'from' => $edges->map(fn (ExtractionItem $edge) => $nodes[$edge->proposal['from']]->proposal['label'] ?? null)->filter()->unique()->values()->all(),
            'to' => $edges->map(fn (ExtractionItem $edge) => $nodes[$edge->proposal['to']]->proposal['label'] ?? null)->filter()->unique()->values()->all(),
        ];
    }

    /**
     * The naming property of a node item, or a placeholder when it is missing.
     */
    private function nodeName(?ExtractionItem $node): string
    {
        $properties = $node?->proposal['properties'] ?? [];

        return (string) ($properties['name'] ?? $properties['title'] ?? '?');
    }

    /**
     * Only global admins may decide on ontology types.
     *
     * @throws AuthorizationException
     */
    private function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->is_global_admin) {
            throw new AuthorizationException('Only a global admin can manage the ontology.');
        }
    }
}
