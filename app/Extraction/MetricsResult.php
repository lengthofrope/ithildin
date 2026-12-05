<?php

namespace App\Extraction;

/**
 * The extraction figures over a set of reviewed notes.
 */
final class MetricsResult
{
    /**
     * @param int $reviewedNotes the reviewed extractions measured
     * @param int $decidedItems the items approved or rejected
     * @param int $approvedWithoutEdits the approved items the reviewer did not edit
     * @param int $duplicates the nodes flagged as duplicating an existing name
     */
    public function __construct(
        public readonly int $reviewedNotes,
        public readonly int $decidedItems,
        public readonly int $approvedWithoutEdits,
        public readonly int $duplicates,
    ) {
    }

    /**
     * The share of decided items approved without edits, or null when nothing was decided.
     */
    public function share(): ?float
    {
        return $this->decidedItems === 0 ? null : $this->approvedWithoutEdits / $this->decidedItems;
    }
}
