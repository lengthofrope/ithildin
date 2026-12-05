<?php

namespace App\Graph;

use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Where a graph write comes from: exactly one source reference (a note, an import row, a realm link or an enrichment) plus author, visibility, origin, status, confidence and validity.
 */
final readonly class Provenance
{
    private const ORIGINS = ['user', 'enrichment'];

    public DateTimeInterface $validFrom;

    /**
     * @param int $authorId the user the facts come from
     * @param NoteVisibility $visibility who may see the edges, inherited from the source
     * @param string|null $sourceNoteId the note the facts come from
     * @param int|null $importRowId the import row the facts come from
     * @param int|null $importBatchId the import batch of that row
     * @param string $origin `user` or `enrichment`
     * @param string $status the review status of the facts
     * @param float $confidence how sure the source is, from 0 to 1
     * @param DateTimeInterface|null $validFrom when the facts start to hold; now when null
     * @param DateTimeInterface|null $validTo when the facts stop holding; open when null
     * @param int|null $realmLinkId the realm link a reviewed SAME_AS edge comes from
     * @param int|null $enrichmentId the stored enrichment the facts come from; origin `enrichment` if and only if set
     * @param string|null $enrichmentSource the external source of the enrichment, such as `discogs`
     * @param string|null $externalId the external id of the enriched entity at that source
     * @param string|null $enrichedNodeId the id of the node the enrichment is about
     *
     * @throws GraphWriteRefused when the source reference is missing, doubled or incomplete, the origin does not match it, or a value is out of range
     */
    public function __construct(
        public int $authorId,
        public NoteVisibility $visibility,
        public ?string $sourceNoteId = null,
        public ?int $importRowId = null,
        public ?int $importBatchId = null,
        public string $origin = 'user',
        public string $status = 'approved',
        public float $confidence = 1.0,
        ?DateTimeInterface $validFrom = null,
        public ?DateTimeInterface $validTo = null,
        public ?int $realmLinkId = null,
        public ?int $enrichmentId = null,
        public ?string $enrichmentSource = null,
        public ?string $externalId = null,
        public ?string $enrichedNodeId = null,
    ) {
        if (count(array_filter([$sourceNoteId, $importRowId, $realmLinkId, $enrichmentId], fn (mixed $source) => $source !== null)) !== 1) {
            throw new GraphWriteRefused('A graph write needs exactly one source reference: a note, an import row, a realm link or an enrichment.');
        }

        $this->assertEnrichmentComplete();

        if (($importRowId === null) !== ($importBatchId === null)) {
            throw new GraphWriteRefused('An import row reference needs its import batch, and only import writes carry one.');
        }

        if (! in_array($origin, self::ORIGINS, true)) {
            throw new GraphWriteRefused("Unknown graph write origin: {$origin}");
        }

        if (($origin === 'enrichment') !== $this->isEnrichment()) {
            throw new GraphWriteRefused('Origin enrichment goes with an enrichment source reference, and only with one.');
        }

        if ($confidence < 0.0 || $confidence > 1.0) {
            throw new GraphWriteRefused("Confidence must be between 0 and 1, got {$confidence}");
        }

        $this->validFrom = $validFrom ?? CarbonImmutable::now();

        if ($validTo !== null && $validTo <= $this->validFrom) {
            throw new GraphWriteRefused('The end of validity must lie after its start.');
        }
    }

    /**
     * The kind of source the facts come from: `note`, `row`, `link` or `enrichment`.
     */
    public function sourceKind(): string
    {
        return match (true) {
            $this->isNoteSourced() => 'note',
            $this->importRowId !== null => 'row',
            $this->isEnrichment() => 'enrichment',
            default => 'link',
        };
    }

    /**
     * The id of the note, import row, realm link or enrichment the facts come from.
     */
    public function sourceId(): string
    {
        return (string) ($this->sourceNoteId ?? $this->importRowId ?? $this->realmLinkId ?? $this->enrichmentId);
    }

    /**
     * The same provenance about another enriched node, such as the survivor of the node the enrichment named.
     */
    public function withEnrichedNodeId(string $enrichedNodeId): self
    {
        return clone($this, ['enrichedNodeId' => $enrichedNodeId]);
    }

    /**
     * Tell whether the facts come from an enrichment.
     */
    public function isEnrichment(): bool
    {
        return $this->enrichmentId !== null;
    }

    /**
     * Tell whether the facts come from a note.
     */
    public function isNoteSourced(): bool
    {
        return $this->sourceNoteId !== null;
    }

    /**
     * The properties every edge of the write carries, without the realm; absent references are left out.
     *
     * @return array<string, mixed>
     */
    public function edgeProperties(): array
    {
        return array_filter([
            'source_note_id' => $this->sourceNoteId,
            'import_row_id' => $this->importRowId,
            'import_batch_id' => $this->importBatchId,
            'realm_link_id' => $this->realmLinkId,
            'enrichment_id' => $this->enrichmentId,
            'enrichment_source' => $this->enrichmentSource,
            'external_id' => $this->externalId,
            'enriched_node_id' => $this->enrichedNodeId,
            'author_id' => $this->authorId,
            'visibility' => $this->visibility->value,
            'origin' => $this->origin,
            'status' => $this->status,
            'confidence' => $this->confidence,
            'valid_from' => $this->validFrom->format(DateTimeInterface::RFC3339_EXTENDED),
            'valid_to' => $this->validTo?->format(DateTimeInterface::RFC3339_EXTENDED),
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * Refuse an enrichment reference without its source, external id and enriched node, and those details on a write that is no enrichment.
     *
     * @throws GraphWriteRefused when the enrichment details do not match the enrichment reference
     */
    private function assertEnrichmentComplete(): void
    {
        $details = [$this->enrichmentSource, $this->externalId, $this->enrichedNodeId];
        $filled = count(array_filter($details, fn (?string $detail) => $detail !== null && $detail !== ''));
        $present = count(array_filter($details, fn (?string $detail) => $detail !== null));

        if ($this->isEnrichment() ? $filled !== count($details) : $present !== 0) {
            throw new GraphWriteRefused('An enrichment reference needs its source, external id and enriched node, and only enrichment writes carry them.');
        }
    }
}
