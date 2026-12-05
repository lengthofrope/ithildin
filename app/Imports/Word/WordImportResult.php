<?php

namespace App\Imports\Word;

use App\Models\ImportBatch;

/**
 * What a Word import did: the batch (null when nothing new was found), the notes created, the chunks skipped as already imported and the files refused by name.
 */
final readonly class WordImportResult
{
    /**
     * @param ImportBatch|null $batch the created batch, or null when no chunk was new
     * @param int $created the number of notes created
     * @param int $skipped the number of chunks skipped because they were imported before
     * @param array<string, string> $rejected the refusal message per file name
     */
    public function __construct(
        public ?ImportBatch $batch,
        public int $created,
        public int $skipped,
        public array $rejected,
    ) {
    }
}
