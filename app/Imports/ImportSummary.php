<?php

namespace App\Imports;

/**
 * The counts of a proposed batch: distinct proposed items that are new, matched or in conflict, and rows that are duplicates or skipped.
 */
final readonly class ImportSummary
{
    /**
     * @param int $new proposed items without an existing node
     * @param int $matched proposed items matched to one existing node
     * @param int $conflict proposed items with several candidates or a clashing external id
     * @param int $duplicate rows already imported
     * @param int $skipped rows missing a mapped identifying value
     */
    public function __construct(
        public int $new = 0,
        public int $matched = 0,
        public int $conflict = 0,
        public int $duplicate = 0,
        public int $skipped = 0,
    ) {
    }

    /**
     * The counts as stored on the batch.
     *
     * @return array{new: int, matched: int, conflict: int, duplicate: int, skipped: int}
     */
    public function toArray(): array
    {
        return [
            'new' => $this->new,
            'matched' => $this->matched,
            'conflict' => $this->conflict,
            'duplicate' => $this->duplicate,
            'skipped' => $this->skipped,
        ];
    }
}
