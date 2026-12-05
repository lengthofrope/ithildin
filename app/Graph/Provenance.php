<?php

namespace App\Graph;

use App\Notes\NoteVisibility;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Where a graph write comes from: exactly one source reference (a note or an import row) plus author, visibility, origin, status, confidence and validity.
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
     *
     * @throws GraphWriteRefused when the source reference is missing, doubled or incomplete, or a value is out of range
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
    ) {
        if (($sourceNoteId === null) === ($importRowId === null)) {
            throw new GraphWriteRefused('A graph write needs exactly one source reference: a note or an import row.');
        }

        if (($importRowId === null) !== ($importBatchId === null)) {
            throw new GraphWriteRefused('An import row reference needs its import batch, and only import writes carry one.');
        }

        if (! in_array($origin, self::ORIGINS, true)) {
            throw new GraphWriteRefused("Unknown graph write origin: {$origin}");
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
     * The kind of source the facts come from: `note` or `row`.
     */
    public function sourceKind(): string
    {
        return $this->isNoteSourced() ? 'note' : 'row';
    }

    /**
     * The id of the note or import row the facts come from.
     */
    public function sourceId(): string
    {
        return (string) ($this->sourceNoteId ?? $this->importRowId);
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
            'author_id' => $this->authorId,
            'visibility' => $this->visibility->value,
            'origin' => $this->origin,
            'status' => $this->status,
            'confidence' => $this->confidence,
            'valid_from' => $this->validFrom->format(DateTimeInterface::RFC3339_EXTENDED),
            'valid_to' => $this->validTo?->format(DateTimeInterface::RFC3339_EXTENDED),
        ], fn (mixed $value) => $value !== null);
    }
}
