<?php

namespace App\Extraction;

use App\Graph\GraphSchema;
use App\Graph\Ontology;
use App\Graph\OntologyAdditionRefused;
use App\Graph\OntologyAdditions;
use App\Graph\UnknownOntologyType;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\OntologyTypeProposal;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Lets a global admin approve or reject types the model proposed and moves the items waiting on them.
 */
class OntologyGovernance
{
    /**
     * @param OntologyAdditions $additions writes approved types to the version-controlled file
     * @param GraphSchema $schema gives a new label its constraint and index
     */
    public function __construct(
        private readonly OntologyAdditions $additions,
        private readonly GraphSchema $schema,
    ) {
    }

    /**
     * Add the type to the ontology and make the items that waited for it reviewable again; the file is written inside the database transaction so a refused addition leaves the proposal open, and the queue workers restart so extraction jobs see the new type.
     *
     * @param list<string> $from Start labels of a relationship type.
     * @param list<string> $to End labels of a relationship type.
     *
     * @throws AuthorizationException when the decider is not a global admin
     * @throws OntologyAdditionRefused when the proposal is decided already or the type cannot be added
     */
    public function approve(OntologyTypeProposal $proposal, User $decider, string $description, array $from = [], array $to = []): void
    {
        $this->assertMayDecide($proposal, $decider);

        DB::transaction(function () use ($proposal, $decider, $description, $from, $to): void {
            $proposal->update(['status' => OntologyTypeProposalStatus::Approved, 'description' => trim($description), 'decided_by' => $decider->id, 'decided_at' => now()]);
            $this->additions->add($proposal->kind, $proposal->name, $description, $from, $to);
            $this->releaseWaitingItems();
        });

        Artisan::call('queue:restart');

        if ($proposal->kind === 'label') {
            $this->schema->apply();
        }
    }

    /**
     * Refuse the type and drop the items that used it.
     *
     * @throws AuthorizationException when the decider is not a global admin
     * @throws OntologyAdditionRefused when the proposal is decided already
     */
    public function reject(OntologyTypeProposal $proposal, User $decider): void
    {
        $this->assertMayDecide($proposal, $decider);

        DB::transaction(function () use ($proposal, $decider): void {
            $proposal->update(['status' => OntologyTypeProposalStatus::Rejected, 'decided_by' => $decider->id, 'decided_at' => now()]);

            $waiting = $this->waitingItems();
            $dropped = $waiting->filter(fn (ExtractionItem $item) => $this->usesType($item, $proposal))->pluck('id')->all();

            foreach ($waiting->where('kind', 'edge') as $edge) {
                if ($this->touches($edge, $waiting, $proposal)) {
                    $dropped[] = $edge->id;
                }
            }

            $this->markDropped($dropped);
        });
    }

    /**
     * Throw unless the decider is a global admin and the proposal is still open.
     *
     * @throws AuthorizationException
     * @throws OntologyAdditionRefused
     */
    private function assertMayDecide(OntologyTypeProposal $proposal, User $decider): void
    {
        if (! $decider->is_global_admin) {
            throw new AuthorizationException('Only a global admin can decide on ontology types.');
        }

        if ($proposal->status !== OntologyTypeProposalStatus::Proposed) {
            throw new OntologyAdditionRefused("The proposal for \"{$proposal->name}\" has been decided already.");
        }
    }

    /**
     * Every waiting item of an extraction that is still in play.
     *
     * @return \Illuminate\Support\Collection<int, ExtractionItem>
     */
    private function waitingItems(): \Illuminate\Support\Collection
    {
        return ExtractionItem::query()
            ->where('status', ExtractionItemStatus::WaitingType)
            ->whereHas('extraction', fn ($query) => $query->where('status', '!=', 'superseded'))
            ->get();
    }

    /**
     * Whether the item is a node with the proposal's label or an edge with its relationship type.
     */
    private function usesType(ExtractionItem $item, OntologyTypeProposal $proposal): bool
    {
        if ($proposal->kind === 'label') {
            return $item->kind === 'node' && ($item->proposal['label'] ?? null) === $proposal->name;
        }

        return $item->kind === 'edge' && ($item->proposal['type'] ?? null) === $proposal->name;
    }

    /**
     * Whether the edge ends at a node of the same extraction that uses the proposal's label.
     *
     * @param \Illuminate\Support\Collection<int, ExtractionItem> $waiting
     */
    private function touches(ExtractionItem $edge, \Illuminate\Support\Collection $waiting, OntologyTypeProposal $proposal): bool
    {
        if ($proposal->kind !== 'label') {
            return false;
        }

        $labelled = $waiting->filter(fn (ExtractionItem $item) => $item->extraction_id === $edge->extraction_id && $this->usesType($item, $proposal))
            ->map(fn (ExtractionItem $item) => $item->key);

        return $labelled->contains($edge->proposal['from'] ?? null) || $labelled->contains($edge->proposal['to'] ?? null);
    }

    /**
     * Move every waiting item whose types are all part of the ontology now to proposed, and drop the edges the new rules forbid.
     */
    private function releaseWaitingItems(): void
    {
        $ontology = new Ontology();
        $waiting = $this->waitingItems();
        $stillWaiting = [];
        $released = [];

        foreach ($waiting->where('kind', 'node') as $node) {
            if (in_array($node->proposal['label'] ?? null, $ontology->labels(), true)) {
                $released[] = $node->id;
            } else {
                $stillWaiting[$node->extraction_id][$node->key] = true;
            }
        }

        $labels = $this->nodeLabels($waiting);
        $dropped = [];

        foreach ($waiting->where('kind', 'edge') as $edge) {
            $from = $edge->proposal['from'] ?? null;
            $to = $edge->proposal['to'] ?? null;

            if (isset($stillWaiting[$edge->extraction_id][$from]) || isset($stillWaiting[$edge->extraction_id][$to])) {
                continue;
            }

            try {
                $ontology->assertRelationship($edge->proposal['type'] ?? '', $labels[$edge->extraction_id][$from] ?? '', $labels[$edge->extraction_id][$to] ?? '');
                $released[] = $edge->id;
            } catch (UnknownOntologyType $e) {
                if ($this->typeKnown($ontology, $edge->proposal['type'] ?? '')) {
                    $dropped[] = $edge->id;
                }
            }
        }

        ExtractionItem::query()->whereIn('id', $released)->update(['status' => ExtractionItemStatus::Proposed]);
        $this->markDropped($dropped);
    }

    /**
     * The label every node item is written with (its edit, else its proposal) by extraction and key.
     *
     * @param \Illuminate\Support\Collection<int, ExtractionItem> $waiting
     *
     * @return array<int, array<string, string>>
     */
    private function nodeLabels(\Illuminate\Support\Collection $waiting): array
    {
        $labels = [];
        $extractionIds = $waiting->where('kind', 'edge')->pluck('extraction_id')->unique()->all();

        foreach (ExtractionItem::query()->where('kind', 'node')->whereIn('extraction_id', $extractionIds)->get() as $node) {
            $labels[$node->extraction_id][$node->key] = ($node->edited ?? $node->proposal)['label'] ?? '';
        }

        return $labels;
    }

    /**
     * Whether the relationship type is part of the ontology.
     */
    private function typeKnown(Ontology $ontology, string $type): bool
    {
        try {
            $ontology->canonicalRelationship($type);

            return true;
        } catch (UnknownOntologyType) {
            return false;
        }
    }

    /**
     * Mark the items dropped, as a reviewer's rejection would not, and mark their extractions reviewed once nothing in them is open any more.
     *
     * @param list<int> $ids
     */
    private function markDropped(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $extractionIds = ExtractionItem::query()->whereIn('id', $ids)->distinct()->pluck('extraction_id')->all();
        ExtractionItem::query()->whereIn('id', $ids)->update(['status' => ExtractionItemStatus::Dropped]);

        Extraction::query()
            ->whereIn('id', $extractionIds)
            ->where('status', ExtractionStatus::Proposed->value)
            ->whereDoesntHave('items', fn ($query) => $query->whereIn('status', [ExtractionItemStatus::Proposed->value, ExtractionItemStatus::WaitingType->value]))
            ->update(['status' => ExtractionStatus::Reviewed->value]);
    }
}
