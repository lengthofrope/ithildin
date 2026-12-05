<?php

namespace App\Extraction;

use App\Graph\EdgeWrite;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Extraction;
use App\Models\ExtractionItem;
use App\Models\NoteFact;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Ramsey\Uuid\Uuid;

/**
 * The human review of an extraction's proposals: every approval goes through the single graph write path with the note as source and is kept as a note fact for rebuilds; a rejection writes nothing.
 */
class ExtractionReview
{
    private const NAMESPACE = '4c0f6f53-6d1e-4f43-9a55-2a8f3c1d7e90';

    /**
     * @param GraphWriter $writer the single write path of the graph
     */
    public function __construct(private readonly GraphWriter $writer)
    {
    }

    /**
     * Approve a proposed item as it stands (its edit when it has one) and write it to the graph.
     *
     * @throws AuthorizationException when the user may not decide on the extraction
     * @throws ReviewDecisionRefused when the item is no longer proposed or an edge endpoint is not approved yet
     */
    public function approve(User $user, ExtractionItem $item): void
    {
        $this->authorize($user, $item->extraction);

        $proposal = $item->edited ?? $item->proposal;
        $payload = $item->kind === 'node' ? $this->nodePayload($item, $proposal) : $this->edgePayload($item, $proposal);

        $this->decide($user, $item, ExtractionItemStatus::Approved, [], $payload);
    }

    /**
     * Reject a proposed item; nothing reaches the graph.
     *
     * @throws AuthorizationException when the user may not decide on the extraction
     * @throws ReviewDecisionRefused when the item is no longer proposed
     */
    public function reject(User $user, ExtractionItem $item): void
    {
        $this->authorize($user, $item->extraction);

        $this->decide($user, $item, ExtractionItemStatus::Rejected);
    }

    /**
     * The graph id a new node item is written under: stable per item, so a rebuild writes the same id.
     */
    public function nodeId(ExtractionItem $item): string
    {
        return $item->linked_node_id ?? Uuid::uuid5(self::NAMESPACE, 'extraction-item|'.$item->id)->toString();
    }

    /**
     * Throw unless the user may decide on the extraction.
     *
     * @throws AuthorizationException
     */
    private function authorize(User $user, Extraction $extraction): void
    {
        if (Gate::forUser($user)->denies('decide', $extraction)) {
            throw new AuthorizationException('You may not review the proposals of this note.');
        }
    }

    /**
     * Claim the still proposed item for the decision and, for an approval, keep the fact and write it in the same database transaction, so a refused graph write leaves the item proposed.
     *
     * @param array<string, mixed> $attributes further columns to set with the decision
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}|null $payload the fact to write, null for none
     *
     * @throws ReviewDecisionRefused when another decision came first
     */
    private function decide(User $user, ExtractionItem $item, ExtractionItemStatus $status, array $attributes = [], ?array $payload = null): void
    {
        DB::transaction(function () use ($user, $item, $status, $attributes, $payload): void {
            $claimed = ExtractionItem::query()
                ->whereKey($item->id)
                ->where('status', ExtractionItemStatus::Proposed->value)
                ->update([...$attributes, 'status' => $status->value, 'decided_by' => $user->id, 'decided_at' => now()]);

            if ($claimed !== 1) {
                throw new ReviewDecisionRefused("Item {$item->key} was already decided.");
            }

            if ($payload !== null) {
                $this->writeFact($item->extraction, $payload);
            }
        });

        $item->refresh();
    }

    /**
     * Keep the fact for rebuilds and write it with the note's author, visibility and time as provenance; an edge carries its own confidence and start of validity.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $payload
     */
    private function writeFact(Extraction $extraction, array $payload): void
    {
        $note = $extraction->note;
        NoteFact::create(['note_id' => $note->id, 'realm_id' => $extraction->realm_id, 'payload' => $payload]);

        $edge = $payload['edges'][0] ?? null;

        $this->writer->write(new GraphWrite(
            realmId: $extraction->realm_id,
            provenance: new Provenance(
                authorId: $note->author_id,
                visibility: $note->visibility,
                sourceNoteId: $note->id,
                confidence: $edge['confidence'] ?? 1.0,
                validFrom: $edge === null ? $note->created_at : CarbonImmutable::parse($edge['valid_from']),
            ),
            nodes: array_map(fn (array $node) => new NodeWrite($node['label'], $node['id'], $node['properties'], $node['create_only'] ?? false), $payload['nodes']),
            edges: array_map(fn (array $edge) => new EdgeWrite($edge['type'], $edge['from'], $edge['to']), $payload['edges']),
        ));
    }

    /**
     * The fact of a node item: the node under its graph id.
     *
     * @param array{label: string, properties: array<string, mixed>} $proposal
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function nodePayload(ExtractionItem $item, array $proposal): array
    {
        return ['nodes' => [['label' => $proposal['label'], 'id' => $this->nodeId($item), 'properties' => $proposal['properties']]], 'edges' => []];
    }

    /**
     * The fact of an edge item between the graph ids of its approved endpoints, with its confidence and start of validity (else the note's time).
     *
     * @param array{from: string, type: string, to: string, valid_from: string|null} $proposal
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     *
     * @throws ReviewDecisionRefused when an endpoint is not approved
     */
    private function edgePayload(ExtractionItem $item, array $proposal): array
    {
        $extraction = $item->extraction;
        $validFrom = $proposal['valid_from'] === null ? $extraction->note->created_at : $this->startOf($proposal['valid_from']);

        return ['nodes' => [], 'edges' => [[
            'type' => $proposal['type'],
            'from' => $this->endpointId($extraction, $proposal['from']),
            'to' => $this->endpointId($extraction, $proposal['to']),
            'confidence' => $item->confidence ?? 1.0,
            'valid_from' => CarbonImmutable::instance($validFrom)->format(DateTimeInterface::RFC3339_EXTENDED),
        ]]];
    }

    /**
     * The graph id of the approved node item with the key.
     *
     * @throws ReviewDecisionRefused when the node is not approved
     */
    private function endpointId(Extraction $extraction, string $key): string
    {
        $node = $extraction->items()->where('kind', 'node')->where('key', $key)->first();

        if ($node?->status !== ExtractionItemStatus::Approved) {
            throw new ReviewDecisionRefused("Approve or link node {$key} before its edges.");
        }

        return $this->nodeId($node);
    }

    /**
     * The first moment of a year, month or day written as YYYY, YYYY-MM or YYYY-MM-DD.
     */
    private function startOf(string $date): DateTimeInterface
    {
        return CarbonImmutable::parse(substr($date.'-01-01', 0, 10), 'UTC')->startOfDay();
    }
}
