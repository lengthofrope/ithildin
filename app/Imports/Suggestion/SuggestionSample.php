<?php

namespace App\Imports\Suggestion;

use App\Models\ImportBatch;

/**
 * The part of an uploaded file a mapping suggestion may show the model: its headers and its first stored rows, each cell cut short.
 */
final readonly class SuggestionSample
{
    public const MAX_ROWS = 10;

    public const MAX_CELL_LENGTH = 200;

    /**
     * @param list<string> $headers the headers of the picked sheet, in file order
     * @param list<array<string, string>> $rows at most the first ten stored rows, keyed by header
     */
    public function __construct(
        public array $headers,
        public array $rows,
    ) {
    }

    /**
     * The sample of a batch: the first ten stored rows by row number, each cell cut to 200 characters, and the headers they are keyed by.
     */
    public static function of(ImportBatch $batch): self
    {
        $rows = $batch->rows()
            ->orderBy('row_number')
            ->limit(self::MAX_ROWS)
            ->pluck('data')
            ->map(fn (array $data): array => array_map(fn (mixed $cell): string => mb_substr((string) $cell, 0, self::MAX_CELL_LENGTH), $data))
            ->values()
            ->all();

        return new self(array_map('strval', array_keys($rows[0] ?? [])), $rows);
    }
}
