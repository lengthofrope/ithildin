<?php

namespace App\Imports\Word;

use App\Models\ImportBatch;

/**
 * What a document import did: the batch (null when nothing new was found), the notes created, the chunks skipped as already imported and the uploads refused with their reason.
 */
final readonly class WordImportResult
{
    /**
     * @param ImportBatch|null $batch the created batch, or null when no chunk was new
     * @param int $created the number of notes created
     * @param int $skipped the number of chunks skipped because they were imported before
     * @param list<array{file: string, reason: string}> $rejected the refusal per rejected upload, in upload order
     */
    public function __construct(
        public ?ImportBatch $batch,
        public int $created,
        public int $skipped,
        public array $rejected,
    ) {
    }
}
